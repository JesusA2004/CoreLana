<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Controladores;

use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Gastos: autorización por acción (Autorizador), Idempotency-Key en
 * operaciones de dinero, supervisor por cabecera y filtro de listados por alcance organizacional.
 */
abstract class ControladorGastos
{
    public const CABECERA_SUPERVISOR = 'X-Autorizacion-Supervisor';

    /** Monto como cadena decimal con máximo 2 decimales (un número JSON se rechaza). */
    public const REGLA_MONTO = ['string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'];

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

    /** Verifica el permiso en el ámbito de la empresa (null = cualquier asignación en la empresa). */
    protected function exigirPermiso(Request $request, string $permiso, bool $nivelEmpresa = false): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, $nivelEmpresa ? AmbitoOperacion::empresa($this->contexto->idRequerido()) : null);

        return $usuario;
    }

    protected function alcance(User $usuario, string $permiso): AlcanceUsuario
    {
        return $this->autorizador instanceof AutorizadorCoreLana
            ? $this->autorizador->alcance($usuario, $permiso)
            : new AlcanceUsuario(true);
    }

    /**
     * Sucursales visibles (null = todas) según el alcance del usuario para el permiso.
     *
     * @return list<int>|null
     */
    protected function sucursalesVisibles(User $usuario, string $permiso): ?array
    {
        $alcance = $this->alcance($usuario, $permiso);
        if ($alcance->total) {
            return null;
        }

        /** @var list<int> $ids */
        $ids = array_map('intval', FiltroAlcance::sucursales($alcance)->where('empresa_id', $this->contexto->idRequerido())->pluck('id')->all());
        $ids = array_values(array_unique(array_merge($ids, array_map('intval', DB::table('nodos_operativos')->whereIn('id', $alcance->nodos === [] ? [0] : $alcance->nodos)->pluck('sucursal_id')->all()))));

        return $ids;
    }

    /** Supervisor autenticado por su propio token Sanctum (cabecera X-Autorizacion-Supervisor), si se envió. */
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
        if (! $supervisor instanceof User || ! $vigente || (int) $acceso->getAttribute('empresa_id') !== $this->contexto->idRequerido() || $supervisor->bloqueado_en !== null) {
            throw new ErrorGasto('supervisor_invalido', 'La credencial del supervisor no es válida para esta empresa.', null, 403);
        }

        return $supervisor;
    }

    /**
     * Ejecuta la operación una sola vez por Idempotency-Key (428 sin cabecera). La repetición devuelve
     * la respuesta original con la cabecera Idempotent-Replayed.
     *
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
