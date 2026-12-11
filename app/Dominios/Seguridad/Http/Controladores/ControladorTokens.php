<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Enums\EstadoSesion;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Http\Recursos\RecursoEmpresaResumen;
use App\Dominios\Seguridad\Http\Solicitudes\SolicitudCambiarEmpresa;
use App\Dominios\Seguridad\Http\Solicitudes\SolicitudEmitirToken;
use App\Dominios\Seguridad\Servicios\AccesoEmpresas;
use App\Dominios\Seguridad\Servicios\EmisorTokens;
use App\Dominios\Seguridad\Servicios\ServicioSesiones;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Autenticación de apps móviles: token Sanctum ligado a empresa + dispositivo.
 */
final class ControladorTokens
{
    public const INTENTOS_POR_MINUTO = 5;

    public function __construct(
        private readonly EmisorTokens $emisor,
        private readonly AccesoEmpresas $acceso,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
        private readonly ServicioSesiones $sesiones,
    ) {}

    public function emitir(SolicitudEmitirToken $solicitud): JsonResponse
    {
        $correo = Str::lower($solicitud->string('correo')->toString());
        $llave = 'api-login:'.sha1($correo.'|'.$solicitud->ip());

        if (RateLimiter::tooManyAttempts($llave, self::INTENTOS_POR_MINUTO)) {
            throw new ExcepcionApi(429, 'demasiados_intentos', 'Demasiados intentos de inicio de sesión.', [
                'reintentar_en_segundos' => RateLimiter::availableIn($llave),
            ]);
        }

        /** @var User|null $usuario */
        $usuario = User::query()->where('email', $correo)->first();

        if ($usuario === null || ! Hash::check($solicitud->string('contrasena')->toString(), $usuario->password)) {
            RateLimiter::hit($llave, 60);
            $this->auditoria->registrar('seguridad.autenticacion.fallida', null, null, null, ['correo_hash' => hash('sha256', $correo)]);

            throw new ExcepcionApi(401, 'credenciales_invalidas', 'Correo o contraseña incorrectos.');
        }

        if ($usuario->estaBloqueado()) {
            throw new ExcepcionApi(403, 'usuario_bloqueado', 'El usuario está bloqueado.');
        }

        $empresa = $this->resolverEmpresa($usuario, $solicitud->input('empresa'));

        /** @var array{identificador: string, plataforma: string, nombre?: string|null, modelo?: string|null, version_app?: string|null} $datos */
        $datos = $solicitud->validated('dispositivo');
        $resultado = $this->emisor->emitir($usuario, $empresa, $datos);

        RateLimiter::clear($llave);

        return $this->respuestaToken($resultado['token'], $empresa, $resultado['dispositivo'], $usuario, 201);
    }

    public function cerrar(Request $request): JsonResponse
    {
        $token = $this->tokenActual($request);
        $this->auditoria->registrar('seguridad.token.revocado', null, null, null, ['token_uuid' => $token->getAttribute('uuid'), 'motivo' => 'cierre_de_sesion']);
        $this->sesiones->marcar([(string) $token->getAttribute('uuid')], EstadoSesion::Cerrada, 'cierre_de_sesion', (int) $token->getAttribute('tokenable_id'));
        $token->delete();

        return new JsonResponse(null, 204);
    }

    /**
     * Emite un token para OTRA empresa del usuario con el mismo dispositivo y revoca el actual.
     */
    public function cambiarEmpresa(SolicitudCambiarEmpresa $solicitud): JsonResponse
    {
        $token = $this->tokenActual($solicitud);
        /** @var User $usuario */
        $usuario = $solicitud->user();
        $empresa = $this->resolverEmpresa($usuario, $solicitud->string('empresa')->toString());

        $dispositivoId = $token->getAttribute('dispositivo_id');
        $hash = $dispositivoId === null ? null : DB::table('dispositivos')->where('id', $dispositivoId)->first(['identificador_hash', 'plataforma']);

        if ($hash === null) {
            throw new ExcepcionApi(422, 'token_sin_dispositivo', 'El token actual no está ligado a un dispositivo.');
        }

        // Registrar/validar el mismo equipo en la otra empresa a partir de su huella.
        $dispositivoDestino = $this->contexto->ejecutarEn($empresa->id, fn () => Dispositivo::query()->where('identificador_hash', $hash->identificador_hash)->first());

        if ($dispositivoDestino === null) {
            throw new ExcepcionApi(403, 'dispositivo_no_registrado', 'El dispositivo no está registrado en esa empresa; inicie sesión en ella.');
        }

        $resultado = $this->emisor->emitirParaDispositivo($usuario, $empresa, $dispositivoDestino);
        $this->sesiones->marcar([(string) $token->getAttribute('uuid')], EstadoSesion::Cerrada, 'cambio_de_empresa', $usuario->id);
        $token->delete();

        return $this->respuestaToken($resultado, $empresa, $dispositivoDestino, $usuario, 201);
    }

    private function resolverEmpresa(User $usuario, mixed $uuid): Empresa
    {
        $empresas = $this->acceso->empresas($usuario);

        if (is_string($uuid) && $uuid !== '') {
            $empresa = $empresas->firstWhere('uuid', $uuid);

            if ($empresa === null) {
                throw new ExcepcionApi(403, 'empresa_no_autorizada', 'No tiene acceso a la empresa indicada.');
            }

            if ($usuario->esSuperadministrador() && ! $this->acceso->puedeEntrarSinPrivilegio($usuario, $empresa->id)) {
                $this->auditoria->registrar('seguridad.superadministrador.token_empresa', $empresa);
            }

            return $empresa;
        }

        if ($empresas->count() === 1 && ! $usuario->esSuperadministrador()) {
            return $empresas->firstOrFail();
        }

        throw new ExcepcionApi(422, $empresas->isEmpty() ? 'sin_empresa' : 'empresa_requerida',
            $empresas->isEmpty() ? 'El usuario no tiene acceso a ninguna empresa activa.' : 'Indique la empresa.',
            $empresas->isEmpty() || $usuario->esSuperadministrador() ? null : ['empresas' => RecursoEmpresaResumen::collection($empresas)->resolve()],
        );
    }

    private function tokenActual(Request $request): PersonalAccessToken
    {
        $usuario = $request->user();
        $token = $usuario instanceof User ? $usuario->currentAccessToken() : null;

        if (! $token instanceof PersonalAccessToken) {
            throw new ExcepcionApi(400, 'sin_token', 'La operación requiere autenticación por token.');
        }

        return $token;
    }

    private function respuestaToken(NewAccessToken $token, Empresa $empresa, Dispositivo $dispositivo, User $usuario, int $estado): JsonResponse
    {
        $expira = $token->accessToken->getAttribute('expires_at');

        return new JsonResponse(['data' => [
            'token' => $token->plainTextToken,
            'tipo' => 'Bearer',
            'expira_en' => $expira?->toIso8601String(),
            'sesion_uuid' => $token->accessToken->getAttribute('uuid'),
            'usuario' => ['uuid' => $usuario->uuid, 'nombre' => $usuario->name, 'correo' => $usuario->email],
            'empresa' => (new RecursoEmpresaResumen($empresa))->resolve(),
            'dispositivo' => ['uuid' => $dispositivo->uuid, 'estado' => $dispositivo->estado->value],
        ]], $estado);
    }
}
