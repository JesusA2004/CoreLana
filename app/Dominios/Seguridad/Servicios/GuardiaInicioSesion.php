<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

use App\Dominios\Comunicaciones\Datos\ContenidoNotificacion;
use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Dominios\Seguridad\Http\ErroresApi;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Endurecimiento del inicio de sesión web (Fortify) y API (token de apps). docs/seguridad.md, "Inicio de sesión".
 *
 * Capas, de la más barata a la más cara:
 *  1. Validación de forma SIN base de datos ni hash (reglas()): correo RFC ≤ 254, contraseña 8–128
 *     (una contraseña enorme no llega a bcrypt), tipos texto; correo recortado y en minúsculas.
 *  2. Campo trampa (`sitio_web`) en el formulario web: si un bot lo llena → mensaje genérico inmediato.
 *  3. Límites por ruta (limites()): 5/min por correo+IP y 20/min por IP, con Retry-After.
 *  4. Bloqueo temporal por cuenta (por hash del correo, exista o no la cuenta): 10 fallos en 15 min
 *     bloquean 15 min; cada bloqueo en las siguientes 24 h duplica la espera (tope 24 h). Se audita
 *     y se avisa a los administradores de las empresas del usuario.
 *  5. Verificación: consulta con bindings, Hash::check contra un hash ficticio si el correo no existe
 *     (tiempo parecido), mismo mensaje para correo inexistente, contraseña mala o cuenta bloqueada/baja.
 */
final class GuardiaInicioSesion
{
    public const CAMPO_TRAMPA = 'sitio_web';

    public const CORREO_MAXIMO = 254;

    public const CONTRASENA_MINIMA = 8;

    public const CONTRASENA_MAXIMA = 128;

    public const INTENTOS_CUENTA_IP_POR_MINUTO = 5;

    public const INTENTOS_IP_POR_MINUTO = 20;

    public const FALLOS_PARA_BLOQUEO = 10;

    public const VENTANA_FALLOS_SEGUNDOS = 900;

    public const BLOQUEO_BASE_SEGUNDOS = 900;

    public const BLOQUEO_MAXIMO_SEGUNDOS = 86400;

    /** Canal → [nombre del limitador de ruta, prefijo de sus llaves]. */
    private const LIMITADORES = ['web' => ['login', 'web-login'], 'api' => ['login-api', 'api-login']];

    public function __construct(
        private readonly RateLimiter $limitador,
        private readonly Cache $cache,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * Reglas baratas (sin consultas). `bail` corta en la primera falla de cada campo.
     *
     * @return array<string, list<string>>
     */
    public static function reglas(string $campoCorreo, string $campoContrasena): array
    {
        return [
            $campoCorreo => ['bail', 'required', 'string', 'max:'.self::CORREO_MAXIMO, 'email:rfc'],
            $campoContrasena => ['bail', 'required', 'string', 'min:'.self::CONTRASENA_MINIMA, 'max:'.self::CONTRASENA_MAXIMA],
        ];
    }

    public static function normalizarCorreo(mixed $valor): mixed
    {
        return is_string($valor) ? Str::lower(trim($valor)) : $valor;
    }

    public static function trampaLlena(Request $solicitud): bool
    {
        $valor = $solicitud->input(self::CAMPO_TRAMPA);

        return $valor !== null && $valor !== '' && $valor !== [];
    }

    /** Registro barato (solo log, sin base de datos) de un envío con el campo trampa lleno. */
    public static function registrarTrampa(Request $solicitud, string $canal): void
    {
        Log::warning('seguridad.autenticacion.trampa', [
            'canal' => $canal,
            'ip_hash' => hash('sha256', (string) $solicitud->ip()),
            'ruta' => $solicitud->path(),
        ]);
    }

    /**
     * Límites por ruta: 5/min por correo+IP y 20/min por IP. Las llaves usan el hash del correo crudo
     * (sin consultar usuarios).
     *
     * @param  callable(Request, int, array<string, mixed>): Response  $respuesta
     * @return list<Limit>
     */
    public static function limites(Request $solicitud, string $campoCorreo, string $prefijo, callable $respuesta): array
    {
        $correo = self::normalizarCorreo($solicitud->input($campoCorreo));
        $correo = is_string($correo) ? $correo : '';
        $ip = (string) $solicitud->ip();
        $alResponder = fn (Request $r, array $cabeceras): Response => $respuesta($r, (int) ($cabeceras['Retry-After'] ?? 60), $cabeceras);

        return [
            Limit::perMinute(self::INTENTOS_CUENTA_IP_POR_MINUTO)->by($prefijo.':cuenta-ip:'.hash('sha256', $correo.'|'.$ip))->response($alResponder),
            Limit::perMinute(self::INTENTOS_IP_POR_MINUTO)->by($prefijo.':ip:'.hash('sha256', $ip))->response($alResponder),
        ];
    }

    /**
     * Respuesta de "espera" para la API (sobre estándar, 429, Retry-After).
     *
     * @param  array<string, mixed>  $cabeceras
     */
    public static function respuestaEsperaApi(int $segundos, array $cabeceras = []): JsonResponse
    {
        return ErroresApi::respuesta(429, 'demasiados_intentos', ErroresApi::esperaDe($segundos),
            ['reintentar_en_segundos' => $segundos], ['Retry-After' => $segundos] + $cabeceras);
    }

    /**
     * Respuesta de "espera" para formularios web: JSON 429 si la pide así; si no, regreso al formulario
     * con el mensaje en el campo de correo (Inertia) y Retry-After.
     *
     * @param  array<string, mixed>  $cabeceras
     */
    public static function respuestaEsperaWeb(Request $solicitud, int $segundos, string $campoCorreo = 'email', array $cabeceras = []): Response
    {
        $mensaje = ErroresApi::esperaDe($segundos);
        $cabeceras = ['Retry-After' => $segundos] + $cabeceras;

        if ($solicitud->expectsJson()) {
            return new JsonResponse(['message' => $mensaje, 'errors' => [$campoCorreo => [$mensaje]]], 429, $cabeceras);
        }

        return back()->withInput($solicitud->only($campoCorreo))->withErrors([$campoCorreo => $mensaje])->withHeaders($cabeceras);
    }

    /** Segundos restantes de bloqueo temporal de la cuenta (0 = libre). Solo caché, sin consultas a usuarios. */
    public function segundosDeBloqueo(string $correo): int
    {
        $hasta = $this->cache->get($this->llave('bloqueo', $correo));

        return is_int($hasta) ? max(0, $hasta - now()->getTimestamp()) : 0;
    }

    /**
     * Verifica credenciales. Devuelve el usuario solo si la contraseña es correcta y la cuenta puede
     * entrar; en cualquier otro caso null (el llamador responde el mensaje genérico).
     */
    public function autenticar(string $correo, string $contrasena, string $canal): ?User
    {
        /** @var User|null $usuario */
        $usuario = User::query()->where('email', $correo)->first();

        if ($usuario === null) {
            // Mismo costo que una contraseña equivocada: no se distingue si el correo existe.
            Hash::check($contrasena, $this->hashFicticio());
            $this->registrarFallo($correo, null, $canal);

            return null;
        }

        if (! Hash::check($contrasena, $usuario->password)) {
            $this->registrarFallo($correo, $usuario, $canal);

            return null;
        }

        $fila = DB::table('users')->where('id', $usuario->id)->first(['bloqueado_en', 'dado_de_baja_en']);

        if ($fila !== null && ($fila->bloqueado_en !== null || $fila->dado_de_baja_en !== null)) {
            $this->auditoria->registrar('seguridad.autenticacion.denegada', $usuario, null, null, [
                'motivo' => $fila->dado_de_baja_en !== null ? 'usuario_dado_de_baja' : 'usuario_bloqueado', 'canal' => $canal,
            ]);

            return null;
        }

        $this->limitador->clear($this->llave('fallos', $correo));
        $this->limpiarLimiteCuentaIp($canal, $correo);

        return $usuario;
    }

    public function registrarFallo(string $correo, ?User $usuario, string $canal): void
    {
        $this->auditoria->registrar('seguridad.autenticacion.fallida', $usuario, null, null, [
            'correo_hash' => hash('sha256', $correo), 'canal' => $canal,
        ]);

        $fallos = $this->limitador->hit($this->llave('fallos', $correo), self::VENTANA_FALLOS_SEGUNDOS);

        if ($fallos < self::FALLOS_PARA_BLOQUEO) {
            return;
        }

        $this->limitador->clear($this->llave('fallos', $correo));
        $nivel = $this->limitador->hit($this->llave('niveles', $correo), self::BLOQUEO_MAXIMO_SEGUNDOS);
        $segundos = (int) min(self::BLOQUEO_BASE_SEGUNDOS * (2 ** max(0, $nivel - 1)), self::BLOQUEO_MAXIMO_SEGUNDOS);
        $this->cache->put($this->llave('bloqueo', $correo), now()->getTimestamp() + $segundos, $segundos);

        $this->auditoria->registrar('seguridad.autenticacion.cuenta_bloqueada_temporalmente', $usuario, null, null, [
            'correo_hash' => hash('sha256', $correo), 'canal' => $canal, 'segundos' => $segundos, 'nivel' => $nivel,
            'cuenta_existe' => $usuario !== null,
        ]);

        if ($usuario !== null) {
            $this->alertarAdministradores($usuario, $segundos);
        }
    }

    /**
     * Aviso in-app a los administradores de cada empresa del usuario. Nunca interrumpe la respuesta
     * del inicio de sesión: cualquier problema solo se registra en el log.
     */
    private function alertarAdministradores(User $usuario, int $segundos): void
    {
        try {
            $contexto = app(ContextoEmpresa::class);
            $notificaciones = app(ServicioNotificaciones::class);
            $titulares = app(ServicioTitulares::class);
            $minutos = (int) ceil($segundos / 60);

            foreach (app(AccesoEmpresas::class)->empresas($usuario) as $empresa) {
                $contexto->ejecutarEn($empresa->id, function () use ($empresa, $usuario, $minutos, $notificaciones, $titulares): void {
                    foreach ($titulares->administradores($empresa->id) as $administradorId) {
                        if ($administradorId === $usuario->id) {
                            continue;
                        }

                        $notificaciones->notificar(
                            DestinatarioNotificacion::usuario($administradorId),
                            new ContenidoNotificacion(
                                'Cuenta bloqueada por intentos fallidos',
                                "La cuenta de {$usuario->name} quedó bloqueada {$minutos} minutos porque alguien intentó entrar muchas veces con una contraseña equivocada. Si no fue esa persona, revisa sus accesos.",
                                CategoriaNotificacion::Seguridad,
                            ),
                            [],
                            [CanalNotificacion::InApp],
                            'seguridad.cuenta_bloqueada:'.$usuario->uuid.':'.now()->getTimestamp(),
                            PrioridadNotificacion::Alta,
                            [],
                            'seguridad',
                        );
                    }
                });
            }
        } catch (Throwable $e) {
            Log::warning('seguridad.autenticacion.alerta_bloqueo_no_enviada', ['usuario_uuid' => $usuario->uuid, 'excepcion' => $e::class]);
        }
    }

    /**
     * Un acceso correcto reinicia el límite por correo+IP de la ruta: en la práctica ese límite cuenta
     * intentos fallidos (alguien con varios equipos no se queda fuera). El límite por IP no se reinicia.
     */
    private function limpiarLimiteCuentaIp(string $canal, string $correo): void
    {
        if (! isset(self::LIMITADORES[$canal]) || ! app()->bound('request')) {
            return;
        }

        [$nombre, $prefijo] = self::LIMITADORES[$canal];
        $llave = $prefijo.':cuenta-ip:'.hash('sha256', $correo.'|'.request()->ip());
        // Mismo formato de llave que ThrottleRequests para limitadores con nombre (con y sin hash).
        $this->limitador->clear(md5($nombre.$llave));
        $this->limitador->clear($nombre.':'.$llave);
    }

    /** Hash bcrypt con el mismo costo configurado, generado una vez y guardado en caché. */
    private function hashFicticio(): string
    {
        $llave = 'seguridad:hash_ficticio:'.config('hashing.driver').':'.config('hashing.bcrypt.rounds');

        return $this->cache->rememberForever($llave, fn (): string => Hash::make(Str::random(40)));
    }

    private function llave(string $tipo, string $correo): string
    {
        return 'seguridad:login:'.$tipo.':'.hash('sha256', $correo);
    }
}
