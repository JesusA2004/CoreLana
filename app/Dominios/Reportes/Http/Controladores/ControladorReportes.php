<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Models\User;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Base de los controladores de Cortes y Reportes: usuario, permiso por acción e idempotencia. */
abstract class ControladorReportes
{
    public function __construct(
        protected readonly Autorizador $autorizador,
        protected readonly ContextoEmpresa $contexto,
    ) {}

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }

    protected function exigirPermiso(Request $request, string $permiso): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso);

        return $usuario;
    }

    /**
     * @param  array<string, mixed>  $contenido
     * @param  Closure(): array{0: array<string, mixed>, 1?: Model|null}  $operacion
     */
    protected function idempotente(Request $request, string $alcance, array $contenido, Closure $operacion, int $estado = 200): JsonResponse
    {
        $clave = (string) $request->header('Idempotency-Key', '');
        if (trim($clave) === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }
        $resultado = app(Idempotencia::class)->ejecutar($alcance, $clave, $contenido, function () use ($operacion) {
            $salida = $operacion();
            $modelo = $salida[1] ?? null;

            return new ResultadoOperacion($salida[0], $modelo?->getMorphClass(), $modelo !== null ? (int) $modelo->getKey() : null);
        }, $this->usuario($request)->id);

        return response()->json($resultado->respuesta, $resultado->repetida ? 200 : $estado, $resultado->repetida ? ['Idempotent-Replayed' => 'true'] : []);
    }
}
