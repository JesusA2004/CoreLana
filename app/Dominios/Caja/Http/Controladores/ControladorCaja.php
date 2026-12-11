<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\SesionCaja;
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
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Caja: autorización por acción en el ámbito de la caja
 * (empresa → sucursal → nodo → caja), Idempotency-Key obligatoria en operaciones de dinero y
 * resolución del supervisor que autoriza en el mismo dispositivo.
 *
 * Supervisor: cabecera `X-Autorizacion-Supervisor` con un token Sanctum del SUPERVISOR (emitido al
 * autenticarse en el dispositivo del cajero). Debe pertenecer a la misma empresa, estar vigente y
 * ser de otro usuario; la segregación y el permiso con monto los valida el servicio
 * (Autorizador::verificarAprobacion). Nunca se acepta un uuid de supervisor sin credencial.
 */
abstract class ControladorCaja
{
    public const CABECERA_SUPERVISOR = 'X-Autorizacion-Supervisor';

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

    protected function autorizar(Request $request, string $permiso, ?Caja $caja = null, ?BigDecimal $monto = null): User
    {
        $usuario = $this->usuario($request);
        $ambito = $caja?->ambito() ?? AmbitoOperacion::empresa($this->contexto->idRequerido());
        $this->autorizador->verificar($usuario, $permiso, $ambito, $monto);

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
     * Ejecuta una operación de dinero con Idempotency-Key (misma clave y contenido ⇒ misma respuesta
     * sin re-ejecutar). La operación devuelve [arreglo de respuesta, modelo principal].
     *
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

    /** Supervisor autenticado por su propio token (cabecera X-Autorizacion-Supervisor), si se envió. */
    protected function supervisor(Request $request): ?User
    {
        $token = trim((string) $request->header(self::CABECERA_SUPERVISOR, ''));
        if ($token === '') {
            return null;
        }
        if (str_starts_with($token, 'Bearer ')) {
            $token = substr($token, 7);
        }

        $acceso = PersonalAccessToken::findToken($token);
        $supervisor = $acceso?->tokenable;
        $vigente = $acceso !== null && ($acceso->expires_at === null || $acceso->expires_at->isFuture());
        if (! $supervisor instanceof User || ! $vigente || (int) $acceso->getAttribute('empresa_id') !== $this->contexto->idRequerido()
            || ($supervisor->bloqueado_en !== null)) {
            throw new ErrorCaja('supervisor_invalido', 'La credencial del supervisor no es válida para esta empresa.', null, 403);
        }

        return $supervisor;
    }

    protected function dispositivoDelToken(Request $request): ?int
    {
        $token = $this->usuario($request)->currentAccessToken();
        $id = $token instanceof PersonalAccessToken ? $token->getAttribute('dispositivo_id') : null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    protected function buscarCaja(string $uuid): Caja
    {
        return Caja::query()->where('uuid', $uuid)->first()
            ?? throw new ErrorCaja('caja_no_encontrada', 'Caja no encontrada.', null, 404);
    }

    /** Usuario por uuid público (la pertenencia a la empresa/ámbito la valida el Autorizador). */
    protected function buscarUsuario(string $uuid, string $campo = 'usuario_uuid'): User
    {
        return User::query()->where('uuid', $uuid)->first()
            ?? throw new ErrorCaja('usuario_no_encontrado', "Usuario no encontrado ({$campo}).", null, 404);
    }

    protected function buscarSesion(string $uuid): SesionCaja
    {
        return SesionCaja::query()->with('caja')->where('uuid', $uuid)->first()
            ?? throw new ErrorCaja('sesion_no_encontrada', 'Sesión de caja no encontrada.', null, 404);
    }

    /**
     * Consultar una sesión: la propia con el permiso base, la de otro usuario con ver_otras.
     */
    protected function autorizarVerSesion(Request $request, SesionCaja $sesion, string $permiso, string $permisoOtras): User
    {
        $usuario = $this->autorizar($request, $permiso, $sesion->caja);
        if ($sesion->usuario_id !== $usuario->id) {
            $this->autorizador->verificar($usuario, $permisoOtras, $sesion->caja->ambito());
        }

        return $usuario;
    }

    /**
     * Regla de validación de montos: cadena decimal positiva con máximo 2 decimales (rechaza números JSON).
     *
     * @return list<string>
     */
    public static function reglaMonto(): array
    {
        return ['required', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/', 'not_regex:/^0+(\.0+)?$/'];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function reglasConteo(string $campo = 'conteo', bool $requerido = true): array
    {
        return [
            $campo => [$requerido ? 'present' : 'sometimes', 'array', 'max:40'],
            "{$campo}.*.tipo" => ['required', 'in:billete,moneda'],
            "{$campo}.*.valor" => ['required', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'],
            "{$campo}.*.cantidad" => ['required', 'integer', 'min:0', 'max:1000000'],
        ];
    }
}
