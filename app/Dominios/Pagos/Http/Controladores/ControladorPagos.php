<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Http\Controladores;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Models\User;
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
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Pagos: autorización por acción (Autorizador con ámbito y monto),
 * Idempotency-Key obligatoria en toda operación de dinero, y reglas comunes de validación.
 */
abstract class ControladorPagos
{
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

    protected function autorizar(Request $request, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, $ambito ?? AmbitoOperacion::empresa($this->contexto->idRequerido()), $monto);

        return $usuario;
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

    protected function dispositivo(User $usuario): ?int
    {
        $token = $usuario->currentAccessToken();
        $id = $token instanceof PersonalAccessToken ? $token->getAttribute('dispositivo_id') : null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    protected function buscarPago(string $uuid): Pago
    {
        return Pago::query()->where('uuid', $uuid)->first() ?? throw ErrorPago::noEncontrado();
    }

    protected function buscarCredito(string $uuid): Credito
    {
        return Credito::query()->where('uuid', $uuid)->first() ?? throw new ErrorPago('credito_no_encontrado', 'Crédito no encontrado.', null, 404);
    }

    protected static function ambitoCredito(Credito $credito): AmbitoOperacion
    {
        return $credito->ambito();
    }

    protected static function respuestaPdf(string $bytes, string $nombre, ?string $sha = null): Response
    {
        return response($bytes, 200, array_filter([
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9_.-]/', '_', $nombre).'"',
            'Cache-Control' => 'private, no-store',
            'X-Documento-Sha256' => $sha,
        ]));
    }

    /**
     * Monto: cadena decimal positiva con máximo 2 decimales (rechaza números JSON / float).
     *
     * @return list<string>
     */
    public static function reglaMonto(): array
    {
        return ['required', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/', 'not_regex:/^0+(\.0+)?$/'];
    }
}
