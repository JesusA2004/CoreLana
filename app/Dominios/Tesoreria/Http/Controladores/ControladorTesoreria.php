<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Permisos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Tesorería: autorización por acción (Autorizador), datos
 * bancarios completos solo con permiso (auditado) e idempotencia por Idempotency-Key.
 */
abstract class ControladorTesoreria
{
    public function __construct(
        protected readonly Autorizador $autorizador,
        protected readonly ContextoEmpresa $contexto,
    ) {}

    protected function autorizar(Request $request, string $permiso, ?int $sucursalId = null, ?BigDecimal $monto = null): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, new AmbitoOperacion($this->contexto->idRequerido(), sucursalId: $sucursalId), $monto);

        return $usuario;
    }

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }

    /**
     * Decide si la respuesta lleva número/CLABE completos; si es así, audita la consulta.
     */
    protected function resolverCompleta(Request $request, ?Model $recurso = null): bool
    {
        $completa = $request->boolean('completa')
            && $this->autorizador->puede($this->usuario($request), Permisos::CUENTA_VER_COMPLETA, AmbitoOperacion::empresa($this->contexto->idRequerido()));
        $request->attributes->set('tesoreria.ver_completa', $completa);

        if ($completa) {
            DB::transaction(fn () => app(Auditoria::class)->registrar('tesoreria.datos_bancarios.consultados', $recurso, null, null, ['ruta' => $request->path()]));
        }

        return $completa;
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
     * Ejecuta la operación una sola vez por Idempotency-Key. La repetición devuelve la respuesta
     * original (200 + cabecera Idempotent-Replayed); la primera, $estado (201 por omisión).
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
