<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Middleware;

use App\Dominios\Organizacion\Servicios\ServicioSuscripcion;
use App\Dominios\Seguridad\Enums\EstadoSesion;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Servicios\AccesoEmpresas;
use App\Dominios\Seguridad\Servicios\ServicioSesiones;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fija la empresa en contexto (ContextoEmpresa + team de spatie) para la solicitud.
 *
 *  - API (token Sanctum): la empresa es la del token. Se valida que el dispositivo del token
 *    siga autorizado y asignado al usuario, que el usuario no esté bloqueado y que conserve
 *    acceso a la empresa. Fallos → 401/403 con sobre de error.
 *  - Web (sesión): empresa activa en sesión (`empresa_activa_id`), validada contra las
 *    asignaciones vigentes del usuario; si no hay, se toma la primera accesible.
 *
 * Debe ir DESPUÉS de la autenticación (auth / auth:sanctum).
 */
final class EstablecerContextoEmpresa
{
    public const CLAVE_SESION = 'empresa_activa_id';

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly AccesoEmpresas $acceso,
        private readonly ServicioSuscripcion $suscripcion,
        private readonly Auditoria $auditoria,
        private readonly ServicioSesiones $sesiones,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if (! $usuario instanceof User) {
            throw new ExcepcionApi(401, 'no_autenticado', 'Se requiere autenticación.');
        }

        if ($usuario->estaBloqueado()) {
            $this->cerrarAccesoBloqueado($request, $usuario);
        }

        $token = $usuario->currentAccessToken();
        $empresaId = $token instanceof PersonalAccessToken
            ? $this->empresaDeToken($usuario, $token)
            : $this->empresaDeSesion($request, $usuario);

        if (! $this->suscripcion->permiteOperar($empresaId)) {
            throw new ExcepcionApi(403, 'suscripcion_inactiva', 'La suscripción de la empresa no está vigente.');
        }

        $this->contexto->establecer($empresaId);
        setPermissionsTeamId($empresaId);
        $usuario->unsetRelation('roles')->unsetRelation('permissions');

        if ($usuario->esSuperadministrador() && ! $this->acceso->puedeEntrarSinPrivilegio($usuario, $empresaId)) {
            $this->auditoria->registrar('seguridad.superadministrador.contexto_empresa', null, null, null, [
                'ruta' => $request->path(), 'metodo' => $request->method(),
            ]);
        }

        return $next($request);
    }

    /**
     * Falla cerrado: un usuario bloqueado/dado de baja pierde el token o la sesión web con la que llega.
     */
    private function cerrarAccesoBloqueado(Request $request, User $usuario): never
    {
        $token = $usuario->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $this->sesiones->marcar([(string) $token->getAttribute('uuid')], EstadoSesion::Revocada, 'usuario_bloqueado', null, $usuario->id);
            $token->delete();

            throw new ExcepcionApi(401, 'usuario_bloqueado', 'El usuario está bloqueado.');
        }

        if ($request->hasSession()) {
            $uuid = $request->session()->get(ServicioSesiones::CLAVE_SESION);
            $this->sesiones->marcar(is_string($uuid) ? [$uuid] : [], EstadoSesion::Revocada, 'usuario_bloqueado', null, $usuario->id);
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }

        throw new ExcepcionApi(403, 'usuario_bloqueado', 'El usuario está bloqueado.');
    }

    private function empresaDeToken(User $usuario, PersonalAccessToken $token): int
    {
        $empresaId = $token->getAttribute('empresa_id');

        if ($empresaId === null) {
            throw new ExcepcionApi(403, 'token_sin_empresa', 'El token no está ligado a una empresa.');
        }

        $dispositivoId = $token->getAttribute('dispositivo_id');

        if ($dispositivoId !== null) {
            $dispositivo = DB::table('dispositivos')->where('id', $dispositivoId)->first(['estado', 'usuario_id', 'ultima_conexion_en']);

            if ($dispositivo === null || $dispositivo->estado !== 'autorizado' || (int) $dispositivo->usuario_id !== $usuario->id) {
                $this->sesiones->marcar([(string) $token->getAttribute('uuid')], EstadoSesion::Revocada, 'dispositivo_no_autorizado', null, $usuario->id);
                $token->delete();

                throw new ExcepcionApi(401, 'dispositivo_no_autorizado', 'El dispositivo ya no está autorizado; inicie sesión de nuevo.');
            }

            if ($dispositivo->ultima_conexion_en === null || now()->subMinutes(5)->greaterThan($dispositivo->ultima_conexion_en)) {
                DB::table('dispositivos')->where('id', $dispositivoId)->update(['ultima_conexion_en' => now()]);
            }
        }

        if (! $this->acceso->puedeEntrar($usuario, (int) $empresaId)) {
            throw new ExcepcionApi(403, 'empresa_no_autorizada', 'El usuario ya no tiene acceso a la empresa.');
        }

        return (int) $empresaId;
    }

    private function empresaDeSesion(Request $request, User $usuario): int
    {
        $sesion = $request->hasSession() ? $request->session() : null;
        $guardada = $sesion?->get(self::CLAVE_SESION);

        if (is_numeric($guardada) && $this->acceso->puedeEntrar($usuario, (int) $guardada)) {
            return (int) $guardada;
        }

        $primera = $usuario->esSuperadministrador() ? null : $this->acceso->empresas($usuario)->first();

        if ($primera === null) {
            throw new ExcepcionApi(403, 'sin_empresa', 'El usuario no tiene acceso a ninguna empresa activa.');
        }

        $sesion?->put(self::CLAVE_SESION, $primera->id);

        return $primera->id;
    }
}
