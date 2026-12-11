<?php

use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\AppMovil;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\PlataformaPush;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Modelos\DispositivoPush;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Servicios\ConfiguracionComunicaciones;
use App\Dominios\Comunicaciones\Servicios\ProcesadorEnvios;
use App\Dominios\Comunicaciones\Servicios\ServicioDispositivosPush;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    Http::preventStrayRequests();
    Mail::fake();
    Cache::flush();
    $this->empresa = comEmpresa();
    comConfigurarFcm($this->empresa);
});

function comFakeFcm(array $respuestasMensajes): void
{
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.acceso-prueba', 'expires_in' => 3599, 'token_type' => 'Bearer']),
        'fcm.googleapis.com/*' => Http::sequence($respuestasMensajes),
    ]);
}

function comDecodificarB64Url(string $parte): string
{
    return (string) base64_decode(strtr($parte, '-_', '+/').str_repeat('=', (4 - strlen($parte) % 4) % 4));
}

it('construye la solicitud HTTP v1 con aserción JWT RS256 válida y mensaje por token', function () {
    $usuario = comInterno($this->empresa);
    app(ServicioDispositivosPush::class)->registrar($usuario, str_repeat('a', 30).'-token-android', PlataformaPush::Android, AppMovil::Gestor);
    comFakeFcm([Http::response(['name' => 'projects/corelana-prueba/messages/0:111'])]);

    app(ServicioNotificaciones::class)->notificar(
        DestinatarioNotificacion::usuario($usuario->id), 'alerta_fuera_de_ruta_gestor',
        ['alerta' => ['hora' => '10:42', 'descripcion' => 'Fuera de geocerca']],
        [CanalNotificacion::Push], 'alerta:1', PrioridadNotificacion::Alta, ['pantalla' => 'alerta_territorio', 'alerta_uuid' => 'u-1'],
    );

    $grabadas = Http::recorded();
    expect($grabadas)->toHaveCount(2);

    /** @var Request $oauth */
    [$oauth] = $grabadas[0];
    // token_uri del JSON se ignora (anti-SSRF): siempre el de Google.
    expect($oauth->url())->toBe('https://oauth2.googleapis.com/token')
        ->and($oauth['grant_type'])->toBe('urn:ietf:params:oauth:grant-type:jwt-bearer');

    [$encabezado, $reclamos, $firma] = explode('.', $oauth['assertion']);
    $h = json_decode(comDecodificarB64Url($encabezado), true);
    $c = json_decode(comDecodificarB64Url($reclamos), true);
    expect($h)->toBe(['alg' => 'RS256', 'typ' => 'JWT'])
        ->and($c['iss'])->toBe('push@corelana-prueba.iam.gserviceaccount.com')
        ->and($c['scope'])->toBe('https://www.googleapis.com/auth/firebase.messaging')
        ->and($c['aud'])->toBe('https://oauth2.googleapis.com/token')
        ->and($c['exp'] - $c['iat'])->toBe(3600);

    $publica = openssl_pkey_get_details(openssl_pkey_get_private(comCuentaServicio()['private_key']))['key'];
    expect(openssl_verify($encabezado.'.'.$reclamos, comDecodificarB64Url($firma), $publica, OPENSSL_ALGO_SHA256))->toBe(1);

    /** @var Request $envio */
    [$envio] = $grabadas[1];
    expect($envio->url())->toBe('https://fcm.googleapis.com/v1/projects/corelana-prueba/messages:send')
        ->and($envio->header('Authorization')[0])->toBe('Bearer ya29.acceso-prueba')
        ->and($envio['message']['token'])->toBe(str_repeat('a', 30).'-token-android')
        ->and($envio['message']['notification']['title'])->toBe('Estás fuera de tu ruta')
        ->and($envio['message']['notification']['body'])->toContain('10:42')
        ->and($envio['message']['data']['pantalla'])->toBe('alerta_territorio')
        ->and($envio['message']['data']['categoria'])->toBe('alerta_operativa')
        ->and($envio['message']['android']['priority'])->toBe('high')
        ->and($envio['message']['apns']['headers']['apns-priority'])->toBe('10');

    $registro = EnvioNotificacion::query()->firstOrFail();
    expect($registro->estado->value)->toBe('enviado')->and($registro->id_externo)->toBe('projects/corelana-prueba/messages/0:111');
});

it('reutiliza el access token en caché y desactiva tokens UNREGISTERED', function () {
    $usuario = comInterno($this->empresa);
    $servicio = app(ServicioDispositivosPush::class);
    $valido = $servicio->registrar($usuario, str_repeat('v', 40), PlataformaPush::Ios, AppMovil::Supervisor);
    $invalido = $servicio->registrar($usuario, str_repeat('x', 40), PlataformaPush::Android, AppMovil::Gestor);
    comFakeFcm([
        Http::response(['name' => 'projects/p/messages/1']),
        Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.',
            'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]]], 404),
        Http::response(['name' => 'projects/p/messages/2']),
    ]);

    app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'a');
    app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'b');

    expect($invalido->fresh()->activo)->toBeFalse()
        ->and($invalido->fresh()->motivo_desactivacion)->toBe('token_invalido')
        ->and($valido->fresh()->activo)->toBeTrue()
        ->and(EnvioNotificacion::query()->where('estado', 'enviado')->count())->toBe(2);
    Http::assertSentCount(4); // 1 OAuth (caché) + 2 + 1 mensajes
});

it('si todos los tokens son inválidos el envío se descarta; los errores temporales se reintentan', function () {
    $usuario = comInterno($this->empresa);
    app(ServicioDispositivosPush::class)->registrar($usuario, str_repeat('z', 40), PlataformaPush::Android, AppMovil::Gestor);
    comFakeFcm([
        Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'Servicio no disponible']], 503),
        Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'The registration token is not a valid FCM registration token',
            'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'INVALID_ARGUMENT']]]], 400),
    ]);

    app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'temp');
    $envio = EnvioNotificacion::query()->firstOrFail();
    expect($envio->estado->value)->toBe('pendiente')->and($envio->error)->toContain('503')->and($envio->intentos)->toBe(1);

    app(ProcesadorEnvios::class)->procesar($envio->id);
    expect($envio->fresh()->estado->value)->toBe('descartado')
        ->and($envio->fresh()->motivo_descarte)->toBe('tokens_invalidos')
        ->and(DispositivoPush::query()->where('activo', true)->count())->toBe(0);
});

it('el usuario cliente solo recibe en la app cliente y el interno en las apps operativas', function () {
    [, $cliente] = comCliente($this->empresa);
    app(ServicioDispositivosPush::class)->registrar($cliente, str_repeat('c', 40), PlataformaPush::Android, AppMovil::Cliente);
    comFakeFcm([Http::response(['name' => 'projects/p/messages/9'])]);

    app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($cliente->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'cli');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'messages:send') && $r['message']['token'] === str_repeat('c', 40));

    expect(fn () => app(ServicioDispositivosPush::class)->registrar($cliente, str_repeat('d', 40), PlataformaPush::Android, AppMovil::Gestor))
        ->toThrow(ErrorComunicaciones::class);
});

it('sin cuenta de servicio configurada el envío falla sin llamar a FCM', function () {
    $otra = comEmpresa();
    $usuario = comInterno($otra);
    app(ServicioDispositivosPush::class)->registrar($usuario, str_repeat('n', 40), PlataformaPush::Android, AppMovil::Gestor);
    Http::fake();

    app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'sin');

    expect(EnvioNotificacion::query()->firstOrFail()->estado->value)->toBe('fallido');
    Http::assertNothingSent();
});

it('guarda la cuenta de servicio cifrada y nunca la expone', function () {
    $valor = DB::table('configuraciones')->where('empresa_id', $this->empresa->id)->where('clave', ConfiguracionComunicaciones::CLAVE_FCM)->value('valor');

    expect((string) $valor)->not->toContain('PRIVATE KEY')->not->toContain('corelana-prueba')
        ->and(app(ConfiguracionComunicaciones::class)->cuentaServicioFcm($this->empresa->id)['project_id'])->toBe('corelana-prueba');
});

describe('API de tokens push', function () {
    it('registra, rota y da de baja el token del dispositivo del token de sesión (tokenApi)', function () {
        $usuario = comInterno($this->empresa, ['comunicaciones.dispositivo_push.registrar_propio', 'comunicaciones.dispositivo_push.eliminar_propio']);
        $encabezados = encabezadosApi($usuario, $this->empresa, 'equipo-gestor-001');

        $uuid = $this->withHeaders($encabezados)->postJson('/api/v1/comunicaciones/dispositivos-push', ['token' => str_repeat('t', 40), 'plataforma' => 'android', 'app' => 'gestor'])
            ->assertCreated()->assertJsonMissingPath('data.token')->json('data.uuid');
        $primero = DispositivoPush::query()->where('uuid', $uuid)->firstOrFail();
        expect($primero->dispositivo_id)->not->toBeNull();

        // Rotación: nuevo token del mismo equipo/app desactiva el anterior.
        olvidarAutenticacion();
        $this->withHeaders($encabezados)->postJson('/api/v1/comunicaciones/dispositivos-push', ['token' => str_repeat('u', 40), 'token_anterior' => str_repeat('t', 40), 'plataforma' => 'android', 'app' => 'gestor'])
            ->assertCreated();
        expect($primero->fresh()->activo)->toBeFalse()->and($primero->fresh()->motivo_desactivacion)->toBe('rotacion');

        // Re-registrar el mismo token es idempotente (200).
        olvidarAutenticacion();
        $nuevo = $this->withHeaders($encabezados)->postJson('/api/v1/comunicaciones/dispositivos-push', ['token' => str_repeat('u', 40), 'plataforma' => 'android', 'app' => 'gestor'])
            ->assertOk()->json('data.uuid');
        expect(DispositivoPush::query()->count())->toBe(2);

        olvidarAutenticacion();
        $this->withHeaders($encabezados)->deleteJson("/api/v1/comunicaciones/dispositivos-push/{$nuevo}")->assertNoContent();
        expect(DispositivoPush::query()->where('activo', true)->count())->toBe(0);
    });

    it('un token visto con otro usuario se reasigna y no puede darse de baja por el usuario anterior', function () {
        $a = comInterno($this->empresa, ['comunicaciones.dispositivo_push.registrar_propio', 'comunicaciones.dispositivo_push.eliminar_propio']);
        $b = comInterno($this->empresa, ['comunicaciones.dispositivo_push.registrar_propio', 'comunicaciones.dispositivo_push.eliminar_propio']);
        $registro = app(ServicioDispositivosPush::class)->registrar($a, str_repeat('s', 40), PlataformaPush::Android, AppMovil::Gestor);
        app(ServicioDispositivosPush::class)->registrar($b, str_repeat('s', 40), PlataformaPush::Android, AppMovil::Gestor);

        expect($registro->fresh()->usuario_id)->toBe($b->id);
        comActuarComo($this, $a, $this->empresa);
        $this->deleteJson("/api/v1/comunicaciones/dispositivos-push/{$registro->uuid}")->assertNotFound();
    });
});
