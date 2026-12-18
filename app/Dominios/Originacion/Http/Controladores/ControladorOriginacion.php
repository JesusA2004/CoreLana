<?php

namespace App\Dominios\Originacion\Http\Controladores;

use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\AmbitoSolicitud;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Originación: autorización por acción (Autorizador con el ámbito
 * de la solicitud), idempotencia por Idempotency-Key, paginación por cursor y resolución de uuid.
 */
abstract class ControladorOriginacion
{
    public function __construct(
        protected readonly Autorizador $autorizador,
        protected readonly ContextoEmpresa $contexto,
    ) {}

    protected function autorizar(Request $request, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, $ambito ?? AmbitoOperacion::empresa($this->contexto->idRequerido()), $monto);

        return $usuario;
    }

    protected function autorizarSolicitud(Request $request, string $permiso, SolicitudCredito $s, ?BigDecimal $monto = null): User
    {
        return $this->autorizar($request, $permiso, AmbitoSolicitud::de($s), $monto);
    }

    /**
     * Autoriza una operación ligada a una sucursal (prospecto, comité, contrato): el ámbito es esa sucursal
     * (o toda la empresa si la unidad no tiene sucursal), para que el personal de sucursal opere lo suyo.
     */
    protected function autorizarEnSucursal(Request $request, string $permiso, ?int $sucursalId, ?int $nodoId = null): User
    {
        return $this->autorizar($request, $permiso, AmbitoSolicitud::paraSucursal($sucursalId, $nodoId));
    }

    /**
     * Autoriza consultas y listados: basta tener el permiso en ALGUNA unidad de la empresa; el listado se
     * restringe después con filtrarPorAlcance() a las unidades donde lo tiene.
     */
    protected function autorizarConsulta(Request $request, string $permiso): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, null);

        return $usuario;
    }

    /**
     * Restringe un listado a las sucursales/nodos donde el usuario tiene el permiso (las filas sin sucursal
     * son de empresa y solo las ve quien tiene el permiso en toda la empresa).
     *
     * @template TModelo of Model
     *
     * @param  Builder<TModelo>  $q
     */
    protected function filtrarPorAlcance(Builder $q, User $usuario, string $permiso, string $columnaSucursal, ?string $columnaNodo = null): void
    {
        if (! $this->autorizador instanceof AutorizadorCoreLana) {
            return; // dobles de prueba
        }
        $a = $this->autorizador->alcance($usuario, $permiso);
        if ($a->total) {
            return;
        }
        $q->where(function ($w) use ($a, $columnaSucursal, $columnaNodo) {
            $w->whereIn($columnaSucursal, $a->sucursales !== [] ? $a->sucursales : [0])
                ->orWhereIn($columnaSucursal, fn ($s) => $s->select('id')->from('sucursales')->whereIn('zona_id', $a->zonas !== [] ? $a->zonas : [0]))
                ->orWhereIn($columnaSucursal, fn ($s) => $s->select('id')->from('sucursales')->whereIn('region_id', $a->regiones !== [] ? $a->regiones : [0]));
            if ($columnaNodo !== null) {
                $w->orWhereIn($columnaNodo, $a->nodos !== [] ? $a->nodos : [0]);
            }
        });
    }

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }

    protected function porPagina(Request $request): int
    {
        return max(1, min(100, (int) $request->query('por_pagina', '25')));
    }

    /**
     * uuid público → id interno dentro de la empresa en contexto (422 si no existe).
     *
     * @param  class-string<Model>  $modelo
     */
    protected function id(string $modelo, ?string $uuid, string $campo): ?int
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }
        $id = $modelo::query()->where('uuid', $uuid)->value('id');
        if ($id === null) {
            throw ErrorOriginacion::validacion([$campo => ["No existe en la empresa: {$campo}."]]);
        }

        return (int) $id;
    }

    /**
     * uuid de usuario → id; debe ser usuario interno con asignación activa en la empresa en contexto.
     */
    protected function idUsuario(?string $uuid, string $campo): ?int
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }
        $empresaId = $this->contexto->idRequerido();
        $id = User::query()->where('uuid', $uuid)
            ->where('tipo_usuario', 'interno')
            ->whereExists(fn ($e) => $e->selectRaw('1')->from('asignaciones_organizacionales as a')
                ->whereColumn('a.usuario_id', 'users.id')->where('a.empresa_id', $empresaId)->where('a.activa', true))
            ->value('id');
        if ($id === null) {
            throw ErrorOriginacion::validacion([$campo => ['El usuario no existe o no pertenece a la empresa.']]);
        }

        return (int) $id;
    }

    protected function claveIdempotencia(Request $request): string
    {
        $clave = (string) $request->header('Idempotency-Key', '');
        if (trim($clave) === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }

        return $clave;
    }

    /**
     * Ejecuta la operación una sola vez por Idempotency-Key. La repetición con el mismo contenido
     * devuelve la respuesta original (200 + Idempotent-Replayed); otro contenido → 409.
     *
     * @param  array<string, mixed>  $contenido
     * @param  Closure(): array{0: array<string, mixed>, 1?: Model|null}  $operacion
     */
    protected function idempotente(Request $request, string $alcance, array $contenido, Closure $operacion, int $estado = 201): JsonResponse
    {
        $resultado = app(Idempotencia::class)->ejecutar($alcance, $this->claveIdempotencia($request), $contenido, function () use ($operacion) {
            $salida = $operacion();
            $modelo = $salida[1] ?? null;

            return new ResultadoOperacion($salida[0], $modelo?->getMorphClass(), $modelo !== null ? (int) $modelo->getKey() : null);
        }, $this->usuario($request)->id);

        return response()->json($resultado->respuesta, $resultado->repetida ? 200 : $estado, $resultado->repetida ? ['Idempotent-Replayed' => 'true'] : []);
    }
}
