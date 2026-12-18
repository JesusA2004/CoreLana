<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Configuración por empresa del dominio (tabla configuraciones de Organización):
 *
 *  comunicaciones.silencio.inicio / .fin          texto "HH:MM" (hora local de la empresa)
 *  comunicaciones.correo.remitente / .nombre_remitente / .responder_a   texto
 *  comunicaciones.fcm.cuenta_servicio             texto: JSON de la cuenta de servicio CIFRADO (Crypt)
 *  comunicaciones.limite.{push|email|sms}_por_minuto   entero (límite de envío por proveedor)
 */
final class ConfiguracionComunicaciones
{
    public const CLAVE_FCM = 'comunicaciones.fcm.cuenta_servicio';

    /** @var array<string, int> */
    private const LIMITES_DEFECTO = ['push' => 600, 'email' => 120, 'sms' => 60, 'in_app' => 100000];

    public function __construct(private readonly ServicioConfiguracion $configuracion) {}

    public function zonaHoraria(int $empresaId): string
    {
        return (string) (DB::table('empresas')->where('id', $empresaId)->value('zona_horaria') ?? config('app.timezone'));
    }

    public function nombreEmpresa(int $empresaId): string
    {
        return (string) DB::table('empresas')->where('id', $empresaId)->value('nombre_comercial');
    }

    /**
     * @return array{inicio: string, fin: string}|null
     */
    public function silencioEmpresa(int $empresaId): ?array
    {
        $inicio = $this->configuracion->obtener($empresaId, 'comunicaciones.silencio.inicio');
        $fin = $this->configuracion->obtener($empresaId, 'comunicaciones.silencio.fin');

        return is_string($inicio) && is_string($fin) && $inicio !== '' && $fin !== '' ? ['inicio' => $inicio, 'fin' => $fin] : null;
    }

    /**
     * @return array{direccion: string, nombre: string, responder_a: string|null}
     */
    public function remitente(int $empresaId): array
    {
        $direccion = $this->configuracion->obtener($empresaId, 'comunicaciones.correo.remitente');
        $nombre = $this->configuracion->obtener($empresaId, 'comunicaciones.correo.nombre_remitente');
        $responder = $this->configuracion->obtener($empresaId, 'comunicaciones.correo.responder_a');

        return [
            'direccion' => is_string($direccion) && $direccion !== '' ? $direccion : (string) config('mail.from.address'),
            'nombre' => is_string($nombre) && $nombre !== '' ? $nombre : $this->nombreEmpresa($empresaId),
            'responder_a' => is_string($responder) && $responder !== '' ? $responder : null,
        ];
    }

    public function limitePorMinuto(int $empresaId, CanalNotificacion $canal): int
    {
        return $this->configuracion->entero($empresaId, "comunicaciones.limite.{$canal->value}_por_minuto", self::LIMITES_DEFECTO[$canal->value]);
    }

    /**
     * @return array{project_id: string, client_email: string, private_key: string, token_uri: string}|null
     */
    public function cuentaServicioFcm(int $empresaId): ?array
    {
        $cifrado = $this->configuracion->obtener($empresaId, self::CLAVE_FCM);
        if (! is_string($cifrado) || $cifrado === '') {
            return self::cuentaServicioPlataforma();
        }

        try {
            $json = json_decode(Crypt::decryptString($cifrado), true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        return is_array($json) ? self::normalizarCuenta($json) : null;
    }

    /**
     * @param  array<string, mixed>  $cuenta  JSON de la cuenta de servicio de Google
     */
    public function guardarCuentaServicioFcm(int $empresaId, array $cuenta, ?int $usuarioId): void
    {
        $normalizada = self::normalizarCuenta($cuenta);
        if ($normalizada === null) {
            throw new ErrorComunicaciones('La cuenta de servicio debe ser de tipo service_account e incluir project_id, client_email y private_key.');
        }

        if (openssl_pkey_get_private($normalizada['private_key']) === false) {
            throw new ErrorComunicaciones('La llave privada de la cuenta de servicio no es válida.');
        }

        $this->configuracion->establecer(
            $empresaId,
            self::CLAVE_FCM,
            TipoConfiguracion::Texto,
            Crypt::encryptString(json_encode($normalizada, JSON_THROW_ON_ERROR)),
            $usuarioId,
            'Cuenta de servicio de Firebase (cifrada)',
        );
    }

    /**
     * @param  array{silencio_inicio?: string|null, silencio_fin?: string|null, remitente?: string|null, nombre_remitente?: string|null, responder_a?: string|null, limite_push_por_minuto?: int|null, limite_email_por_minuto?: int|null, limite_sms_por_minuto?: int|null}  $datos
     */
    public function guardarGenerales(int $empresaId, array $datos, ?int $usuarioId): void
    {
        $textos = [
            'silencio_inicio' => 'comunicaciones.silencio.inicio',
            'silencio_fin' => 'comunicaciones.silencio.fin',
            'remitente' => 'comunicaciones.correo.remitente',
            'nombre_remitente' => 'comunicaciones.correo.nombre_remitente',
            'responder_a' => 'comunicaciones.correo.responder_a',
        ];
        foreach ($textos as $campo => $clave) {
            if (array_key_exists($campo, $datos)) {
                $this->configuracion->establecer($empresaId, $clave, TipoConfiguracion::Texto, (string) ($datos[$campo] ?? ''), $usuarioId);
            }
        }

        foreach (['push', 'email', 'sms'] as $canal) {
            $campo = "limite_{$canal}_por_minuto";
            if (isset($datos[$campo])) {
                $this->configuracion->establecer($empresaId, "comunicaciones.limite.{$canal}_por_minuto", TipoConfiguracion::Entero, (int) $datos[$campo], $usuarioId);
            }
        }
    }

    /**
     * Respaldo de plataforma (config/comunicaciones.php): solo con FCM_HABILITADO=true y un JSON de
     * cuenta de servicio legible en FCM_CREDENCIALES_RUTA. FCM_PROJECT_ID, si se indica, manda sobre el
     * del JSON. Sin eso el push queda deshabilitado (estado honesto: el envío se descarta, nunca se finge).
     *
     * @return array{project_id: string, client_email: string, private_key: string, token_uri: string}|null
     */
    public static function cuentaServicioPlataforma(): ?array
    {
        $ruta = config('comunicaciones.fcm.credenciales_ruta');
        if (! (bool) config('comunicaciones.fcm.habilitado', false) || ! is_string($ruta) || $ruta === '' || ! is_file($ruta)) {
            return null;
        }

        $contenido = @file_get_contents($ruta);
        try {
            $json = is_string($contenido) ? json_decode($contenido, true, 16, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($json)) {
            return null;
        }

        $proyecto = config('comunicaciones.fcm.project_id');
        if (is_string($proyecto) && $proyecto !== '') {
            $json['project_id'] = $proyecto;
        }

        return self::normalizarCuenta($json);
    }

    /**
     * @param  array<mixed>  $cuenta
     * @return array{project_id: string, client_email: string, private_key: string, token_uri: string}|null
     */
    private static function normalizarCuenta(array $cuenta): ?array
    {
        if (($cuenta['type'] ?? 'service_account') !== 'service_account') {
            return null;
        }

        foreach (['project_id', 'client_email', 'private_key'] as $campo) {
            if (! isset($cuenta[$campo]) || ! is_string($cuenta[$campo]) || $cuenta[$campo] === '') {
                return null;
            }
        }

        // token_uri fijo (no se acepta el del JSON): evita SSRF hacia destinos arbitrarios.
        return [
            'project_id' => $cuenta['project_id'],
            'client_email' => $cuenta['client_email'],
            'private_key' => $cuenta['private_key'],
            'token_uri' => ClienteFcm::URI_TOKEN,
        ];
    }
}
