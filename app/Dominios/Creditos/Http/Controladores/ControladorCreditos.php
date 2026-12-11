<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Http\Controladores;

use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\Credito;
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
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Créditos: permiso por acción en el ámbito de la sucursal del crédito,
 * filtro de listados por alcance del usuario e Idempotency-Key en operaciones financieras.
 */
abstract class ControladorCreditos
{
    public const CABECERA_AUTORIZADOR = 'X-Autorizacion-Supervisor';

    public const REGLA_MONTO = ['required', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'];

    public function __construct(
        protected readonly Autorizador $autorizador,
        protected readonly ContextoEmpresa $contexto,
        protected readonly Idempotencia $idempotencia,
    ) {}

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }

    protected function autorizar(Request $request, string $permiso, ?Credito $credito = null, ?BigDecimal $monto = null): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, $credito?->ambito() ?? AmbitoOperacion::empresa($this->contexto->idRequerido()), $monto);

        return $usuario;
    }

    protected function buscarCredito(string $uuid): Credito
    {
        /** @var Credito|null $c */
        $c = Credito::query()->with('saldo')->where('uuid', $uuid)->first();

        return $c ?? throw ErrorCredito::noEncontrado();
    }

    /**
     * Restringe un listado a las unidades organizacionales donde el usuario tiene el permiso.
     *
     * @param  Builder<Credito>  $q
     */
    protected function filtrarPorAlcance(Builder $q, User $usuario, string $permiso): void
    {
        if (! $this->autorizador instanceof AutorizadorCoreLana) {
            return; // dobles de prueba: el permiso ya se verificó a nivel empresa
        }
        $a = $this->autorizador->alcance($usuario, $permiso);
        if ($a->total) {
            return;
        }
        $q->where(function ($w) use ($a) {
            $w->whereIn('creditos.sucursal_id', $a->sucursales !== [] ? $a->sucursales : [0])
                ->orWhereIn('creditos.nodo_id', $a->nodos !== [] ? $a->nodos : [0])
                ->orWhereIn('creditos.sucursal_id', fn ($s) => $s->select('id')->from('sucursales')->whereIn('zona_id', $a->zonas !== [] ? $a->zonas : [0]))
                ->orWhereIn('creditos.sucursal_id', fn ($s) => $s->select('s.id')->from('sucursales as s')->join('zonas as z', 'z.id', '=', 's.zona_id')
                    ->whereIn('z.region_id', $a->regiones !== [] ? $a->regiones : [0]));
        });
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
     * @param  array<string, mixed>  $contenido
     * @param  Closure(): array{0: array<string, mixed>, 1: Model}  $operacion
     */
    protected function idempotente(Request $request, string $alcance, array $contenido, Closure $operacion, int $estadoNuevo = 201): JsonResponse
    {
        $usuario = $this->usuario($request);
        $resultado = $this->idempotencia->ejecutar($alcance, $this->claveIdempotencia($request), $contenido, function () use ($operacion) {
            [$respuesta, $modelo] = $operacion();

            return new ResultadoOperacion(['data' => $respuesta], $modelo->getMorphClass(), (int) $modelo->getKey());
        }, $usuario->id);

        return response()->json($resultado->respuesta, $resultado->repetida ? 200 : $estadoNuevo);
    }

    /** Usuario que autoriza en el mismo dispositivo (su propio token en X-Autorizacion-Supervisor). */
    protected function autorizadorPresente(Request $request): ?User
    {
        $token = trim((string) $request->header(self::CABECERA_AUTORIZADOR, ''));
        if ($token === '') {
            return null;
        }
        if (str_starts_with($token, 'Bearer ')) {
            $token = substr($token, 7);
        }
        $acceso = PersonalAccessToken::findToken($token);
        $usuario = $acceso?->tokenable;
        $vigente = $acceso !== null && ($acceso->expires_at === null || $acceso->expires_at->isFuture());
        if (! $usuario instanceof User || ! $vigente || (int) $acceso->getAttribute('empresa_id') !== $this->contexto->idRequerido()) {
            throw new ErrorCredito('autorizador_invalido', 'La credencial de quien autoriza no es válida para esta empresa.', null, 403);
        }

        return $usuario;
    }

    protected function buscarUsuarioId(string $uuid, string $campo): int
    {
        $id = User::query()->where('uuid', $uuid)->where('tipo_usuario', 'interno')
            ->whereExists(fn ($e) => $e->selectRaw('1')->from('asignaciones_organizacionales as a')
                ->whereColumn('a.usuario_id', 'users.id')->where('a.empresa_id', $this->contexto->idRequerido())->where('a.activa', true))
            ->value('id');

        return $id !== null ? (int) $id : throw new ErrorCredito('usuario_no_encontrado', "Usuario no encontrado ({$campo}).", [$campo => ['El usuario no existe o no pertenece a la empresa.']], 422);
    }

    protected function idPorUuid(string $tabla, ?string $uuid, string $campo): ?int
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }
        $id = DB::table($tabla)->where('empresa_id', $this->contexto->idRequerido())->where('uuid', $uuid)->value('id');

        return $id !== null ? (int) $id : throw new ErrorCredito('referencia_invalida', "No existe {$campo}.", [$campo => ['No existe en la empresa.']], 422);
    }
}
