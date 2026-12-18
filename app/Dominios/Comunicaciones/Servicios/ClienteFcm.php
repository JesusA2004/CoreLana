<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Datos\RespuestaFcm;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente mínimo de Firebase Cloud Messaging HTTP v1 (sin SDK).
 *
 * OAuth2 de cuenta de servicio: JWT RS256 firmado con openssl
 *   header  {"alg":"RS256","typ":"JWT"}
 *   claims  {iss: client_email, scope: firebase.messaging, aud: token_uri, iat, exp: iat+3600}
 * intercambiado en token_uri (grant_type jwt-bearer) por un access token que se guarda
 * cifrado en caché por empresa (a lo más 50 min). APNs (iOS) y Web Push se entregan a través de FCM.
 * Cuenta de servicio: la de la empresa o, de respaldo, la de plataforma (config/comunicaciones.php).
 * Clasificación de errores: UNREGISTERED / 404 ⇒ token muerto (se desactiva); 429, 401 y 5xx ⇒
 * reintentable; 400 y 403 ⇒ permanente. Nunca se registran tokens ni la llave privada.
 */
final class ClienteFcm
{
    public const URI_TOKEN = 'https://oauth2.googleapis.com/token';

    public const ALCANCE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function __construct(private readonly ConfiguracionComunicaciones $configuracion) {}

    public function configurado(int $empresaId): bool
    {
        return $this->configuracion->cuentaServicioFcm($empresaId) !== null;
    }

    /**
     * @param  array<string, mixed>  $mensaje  objeto "message" de FCM v1 (incluye token)
     */
    public function enviar(int $empresaId, array $mensaje): RespuestaFcm
    {
        $cuenta = $this->configuracion->cuentaServicioFcm($empresaId);
        if ($cuenta === null) {
            return new RespuestaFcm(RespuestaFcm::ERROR, error: 'FCM no está configurado para la empresa.', codigo: 'sin_configuracion');
        }

        try {
            $acceso = $this->tokenAcceso($empresaId, $cuenta);
            $respuesta = Http::withToken($acceso)
                ->acceptJson()
                ->timeout(max(1, (int) config('comunicaciones.fcm.timeout_segundos', 10)))
                ->post("https://fcm.googleapis.com/v1/projects/{$cuenta['project_id']}/messages:send", ['message' => $mensaje]);
        } catch (ConnectionException $e) {
            return new RespuestaFcm(RespuestaFcm::REINTENTABLE, error: 'Conexión con FCM: '.$e->getMessage(), codigo: 'conexion');
        } catch (RuntimeException $e) {
            return new RespuestaFcm(RespuestaFcm::REINTENTABLE, error: $e->getMessage(), codigo: 'oauth2');
        }

        if ($respuesta->successful()) {
            return new RespuestaFcm(RespuestaFcm::OK, idExterno: (string) $respuesta->json('name'));
        }

        if ($respuesta->status() === 401) {
            Cache::forget($this->llaveCache($empresaId, $cuenta['client_email']));
        }

        return self::clasificarError($respuesta);
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string, token_uri: string}  $cuenta
     */
    public function asercion(array $cuenta, int $ahora): string
    {
        $b64 = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $encabezado = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $reclamos = $b64((string) json_encode([
            'iss' => $cuenta['client_email'],
            'scope' => self::ALCANCE,
            'aud' => $cuenta['token_uri'],
            'iat' => $ahora,
            'exp' => $ahora + 3600,
        ], JSON_UNESCAPED_SLASHES));

        $firma = '';
        $llave = openssl_pkey_get_private($cuenta['private_key']);
        if ($llave === false || ! openssl_sign($encabezado.'.'.$reclamos, $firma, $llave, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('No se pudo firmar la aserción de la cuenta de servicio FCM.');
        }

        return $encabezado.'.'.$reclamos.'.'.$b64($firma);
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string, token_uri: string}  $cuenta
     */
    private function tokenAcceso(int $empresaId, array $cuenta): string
    {
        $llave = $this->llaveCache($empresaId, $cuenta['client_email']);
        $guardado = Cache::get($llave);
        if (is_string($guardado)) {
            return Crypt::decryptString($guardado);
        }

        $respuesta = Http::asForm()->acceptJson()->timeout(10)->post($cuenta['token_uri'], [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $this->asercion($cuenta, time()),
        ]);

        $token = $respuesta->json('access_token');
        if (! $respuesta->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('OAuth de FCM rechazado (HTTP '.$respuesta->status().').');
        }

        // Vigencia de Google (≈ 3600 s) menos 5 min, y a lo más comunicaciones.fcm.minutos_cache_token (50).
        $tope = max(1, (int) config('comunicaciones.fcm.minutos_cache_token', 50)) * 60;
        $vigencia = min($tope, max(60, ((int) ($respuesta->json('expires_in') ?? 3600)) - 300));
        Cache::put($llave, Crypt::encryptString($token), $vigencia);

        return $token;
    }

    private function llaveCache(int $empresaId, string $cuenta): string
    {
        return "empresas:{$empresaId}:comunicaciones:fcm:acceso:".sha1($cuenta);
    }

    private static function clasificarError(Response $respuesta): RespuestaFcm
    {
        $estado = $respuesta->status();
        $codigo = null;
        foreach ((array) $respuesta->json('error.details', []) as $detalle) {
            if (is_array($detalle) && isset($detalle['errorCode'])) {
                $codigo = (string) $detalle['errorCode'];
            }
        }
        $estadoGoogle = $respuesta->json('error.status');
        $codigoProveedor = $codigo ?? (is_string($estadoGoogle) && $estadoGoogle !== '' ? $estadoGoogle : 'HTTP '.$estado);
        $mensaje = mb_substr('FCM HTTP '.$estado.' '.($codigo ?? (string) $respuesta->json('error.status')).': '.(string) $respuesta->json('error.message'), 0, 900);

        if (in_array($codigo, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true) || $estado === 404
            || ($codigo === 'INVALID_ARGUMENT' && str_contains(strtolower((string) $respuesta->json('error.message')), 'registration token'))) {
            return new RespuestaFcm(RespuestaFcm::TOKEN_INVALIDO, error: $mensaje, codigo: $codigoProveedor);
        }

        if ($estado === 429 || $estado === 401 || $estado >= 500 || in_array($codigo, ['QUOTA_EXCEEDED', 'UNAVAILABLE', 'INTERNAL'], true)) {
            return new RespuestaFcm(RespuestaFcm::REINTENTABLE, error: $mensaje, codigo: $codigoProveedor);
        }

        return new RespuestaFcm(RespuestaFcm::ERROR, error: $mensaje, codigo: $codigoProveedor);
    }
}
