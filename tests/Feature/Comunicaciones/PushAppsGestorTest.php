<?php

use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\AppMovil;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\PlataformaPush;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Escuchas\NotificarOperacionGestor;
use App\Dominios\Comunicaciones\Modelos\DispositivoPush;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Servicios\ClienteFcm;
use App\Dominios\Comunicaciones\Servicios\ConfiguracionComunicaciones;
use App\Dominios\Comunicaciones\Servicios\ProcesadorEnvios;
use App\Dominios\Comunicaciones\Servicios\ResolutorDestinoApp;
use App\Dominios\Comunicaciones\Servicios\ServicioDispositivosPush;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/ayudantes.php';

/*
| Push al estilo de auditoria (FCM HTTP v1): token OAuth en caché ≤ 50 min, canal Android «avisos»,
| bloques apns/webpush, data solo con ids + enlace profundo por app, UNREGISTERED desactiva el token,
| 3 intentos con espera exponencial, contrato de registro de las apps y avisos operativos al gestor.
| Nunca sale a Google: Http::fake + preventStrayRequests.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    Mail::fake();
    Cache::flush();
    $this->empresa = comEmpresa();
    comConfigurarFcm($this->empresa);
});

function pagFake(array $mensajes): void
{
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.prueba', 'expires_in' => 3599, 'token_type' => 'Bearer']),
        'fcm.googleapis.com/*' => Http::sequence($mensajes),
    ]);
}

it('cachea el token OAuth a lo más 50 minutos (luego firma una aserción nueva)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'UTC'));
    pagFake([Http::response(['name' => 'projects/p/messages/1']), Http::response(['name' => 'projects/p/messages/2']), Http::response(['name' => 'projects/p/messages/3'])]);
    $fcm = app(ClienteFcm::class);

    $fcm->enviar($this->empresa->id, ['token' => str_repeat('a', 40)]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:49', 'UTC'));
    $fcm->enviar($this->empresa->id, ['token' => str_repeat('a', 40)]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:51', 'UTC'));
    $r = $fcm->enviar($this->empresa->id, ['token' => str_repeat('a', 40)]);

    expect($r->estado)->toBe('ok')->and($r->idExterno)->toBe('projects/p/messages/3');
    expect(collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'oauth2'))->count())->toBe(2);
});

it('arma el mensaje con canal «avisos», apns, data solo con ids y el enlace profundo de la app del gestor', function () {
    $gestor = comInterno($this->empresa);
    app(ServicioDispositivosPush::class)->registrar($gestor, str_repeat('g', 40), PlataformaPush::Android, AppMovil::Gestor);
    pagFake([Http::response(['name' => 'projects/p/messages/7'])]);
    $alerta = (string) Str::uuid7();

    app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($gestor->id), 'alerta_fuera_de_ruta_gestor',
        ['alerta' => ['hora' => '10:42', 'descripcion' => 'Fuera de geocerca']], [CanalNotificacion::Push], 'k1', PrioridadNotificacion::Alta,
        ['pantalla' => 'alerta_ruta', 'alerta_uuid' => $alerta]);

    Http::assertSent(function (Request $r) use ($alerta) {
        if (! str_contains($r->url(), 'messages:send')) {
            return false;
        }
        $m = $r['message'];

        return $m['android'] === ['priority' => 'high', 'notification' => ['channel_id' => 'avisos']]
            && $m['apns']['headers']['apns-priority'] === '10'
            && ! isset($m['webpush'])
            && $m['data']['destino'] === 'alerta'
            && $m['data']['enlace'] === 'corelana-gestor://alertas/'.$alerta
            && collect($m['data'])->every(fn ($v) => is_string($v));
    });
});

it('en web usa el bloque webpush con enlace y sin bloque android', function () {
    $usuario = comInterno($this->empresa);
    app(ServicioDispositivosPush::class)->registrar($usuario, str_repeat('w', 40), PlataformaPush::Web, AppMovil::Supervisor);
    pagFake([Http::response(['name' => 'projects/p/messages/8'])]);

    app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'web');

    $notificacion = Notificacion::query()->sole();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'messages:send')
        && ! isset($r['message']['android'])
        && $r['message']['webpush']['fcm_options']['link'] === url('/notificaciones').'?abrir='.$notificacion->uuid);
});

it('UNREGISTERED desactiva el token y queda el código del proveedor en el envío', function () {
    $usuario = comInterno($this->empresa);
    $registro = app(ServicioDispositivosPush::class)->registrar($usuario, str_repeat('m', 40), PlataformaPush::Android, AppMovil::Gestor);
    pagFake([Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.',
        'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]]], 404)]);

    app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'muerto');

    $envio = EnvioNotificacion::query()->sole();
    expect($registro->fresh()->activo)->toBeFalse()
        ->and($envio->estado->value)->toBe('descartado')
        ->and($envio->codigo_error)->toBe('UNREGISTERED')
        ->and($envio->ultimo_intento_en)->not->toBeNull();
});

it('el push se intenta 3 veces con espera exponencial y luego queda fallido', function () {
    $usuario = comInterno($this->empresa);
    app(ServicioDispositivosPush::class)->registrar($usuario, str_repeat('r', 40), PlataformaPush::Android, AppMovil::Gestor);
    $caido = Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'No disponible']], 503);
    pagFake([$caido, $caido, $caido]);

    expect(ProcesadorEnvios::politicaReintento(CanalNotificacion::Push))->toBe([3, [15, 60, 240]]);

    app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'caido');
    $envio = EnvioNotificacion::query()->sole();
    $procesador = app(ProcesadorEnvios::class);

    $espera2 = $procesador->procesar($envio->id);
    $espera3 = $procesador->procesar($envio->id);

    expect($espera2)->toBe(60)->and($espera3)->toBeNull()
        ->and($envio->fresh()->estado->value)->toBe('fallido')
        ->and($envio->fresh()->intentos)->toBe(3)
        ->and($envio->fresh()->codigo_error)->toBe('UNAVAILABLE');
});

it('usa la cuenta de servicio de plataforma cuando la empresa no tiene la suya', function () {
    $otra = comEmpresa();
    $ruta = storage_path('framework/testing/fcm-'.Str::random(8).'.json');
    @mkdir(dirname($ruta), 0777, true);
    file_put_contents($ruta, json_encode(comCuentaServicio()));

    try {
        expect(app(ConfiguracionComunicaciones::class)->cuentaServicioFcm($otra->id))->toBeNull();

        config(['comunicaciones.fcm.habilitado' => true, 'comunicaciones.fcm.credenciales_ruta' => $ruta, 'comunicaciones.fcm.project_id' => 'plataforma-123']);
        $cuenta = app(ConfiguracionComunicaciones::class)->cuentaServicioFcm($otra->id);

        expect($cuenta['project_id'])->toBe('plataforma-123')
            ->and($cuenta['token_uri'])->toBe(ClienteFcm::URI_TOKEN)
            // La empresa con cuenta propia sigue usando la suya.
            ->and(app(ConfiguracionComunicaciones::class)->cuentaServicioFcm($this->empresa->id)['project_id'])->toBe('corelana-prueba');
    } finally {
        @unlink($ruta);
    }
});

it('resuelve el destino por audiencia y cae a la bandeja si la app no lo tiene', function () {
    $r = app(ResolutorDestinoApp::class);
    $uuid = (string) Str::uuid7();

    expect($r->resolver(['pantalla' => 'pago', 'pago_uuid' => $uuid], AppMovil::Gestor))
        ->toBe(['destino' => 'pago', 'ruta' => 'pagos/'.$uuid, 'enlace' => 'corelana-gestor://pagos/'.$uuid])
        ->and($r->resolver(['pantalla' => 'recibo', 'recibo_uuid' => $uuid], AppMovil::Cliente)['enlace'])->toBe('corelana-cliente://recibos/'.$uuid)
        ->and($r->resolver(['pantalla' => 'ruta_dia'], AppMovil::Gestor)['enlace'])->toBe('corelana-gestor://ruta/hoy')
        ->and($r->resolver(['pantalla' => 'alerta_ruta', 'alerta_uuid' => $uuid], AppMovil::Cliente)['destino'])->toBe('bandeja')
        ->and($r->resolver(['pantalla' => 'revision', 'operacion_uuid' => '../../x'], AppMovil::Gestor)['destino'])->toBe('bandeja')
        ->and($r->resolver(null, AppMovil::Gestor)['enlace'])->toBe('corelana-gestor://bandeja');
});

describe('contrato de registro de las apps (/api/v1/dispositivos/push)', function () {
    it('registra con fcm_token e identificador de instalación, rota por equipo y da de baja al cerrar sesión', function () {
        $gestor = comInterno($this->empresa, ['comunicaciones.dispositivo_push.registrar_propio', 'comunicaciones.dispositivo_push.eliminar_propio']);
        comActuarComo($this, $gestor, $this->empresa);
        $cuerpo = ['fcm_token' => str_repeat('p', 40), 'plataforma' => 'android', 'identificador_dispositivo' => 'inst-abc-123', 'version_app' => '1.4.0'];

        $this->postJson('/api/v1/dispositivos/push', $cuerpo)->assertCreated()
            ->assertJsonPath('data.app', 'gestor')->assertJsonPath('data.version_app', '1.4.0')->assertJsonMissingPath('data.fcm_token');
        $this->postJson('/api/v1/dispositivos/push', ['fcm_token' => str_repeat('q', 40)] + $cuerpo)->assertCreated();

        expect(DispositivoPush::query()->where('activo', true)->pluck('token_hash')->all())->toBe([DispositivoPush::hashToken(str_repeat('q', 40))])
            ->and(DispositivoPush::query()->where('motivo_desactivacion', 'rotacion')->count())->toBe(1);

        $this->postJson('/api/v1/dispositivos/push', ['plataforma' => 'android'])->assertUnprocessable()
            ->assertJsonPath('errors.fcm_token.0', 'Falta el token de notificaciones del dispositivo.');
        $this->deleteJson('/api/v1/dispositivos/push', [])->assertUnprocessable();
        $this->deleteJson('/api/v1/dispositivos/push', ['identificador_dispositivo' => 'inst-abc-123'])->assertNoContent();
        $this->deleteJson('/api/v1/dispositivos/push', ['fcm_token' => str_repeat('q', 40)])->assertNoContent(); // idempotente

        expect(DispositivoPush::query()->where('activo', true)->count())->toBe(0);
    });

    it('un usuario cliente registra la app cliente sin indicarla', function () {
        [, $cliente] = comCliente($this->empresa, permisos: ['comunicaciones.dispositivo_push.registrar_propio']);
        comActuarComo($this, $cliente, $this->empresa);

        $this->postJson('/api/v1/dispositivos/push', ['fcm_token' => str_repeat('k', 40), 'plataforma' => 'ios'])->assertCreated()
            ->assertJsonPath('data.app', 'cliente');
    });
});

describe('avisos operativos al gestor', function () {
    beforeEach(fn () => Queue::fake());

    it('nueva ruta, cobertura, rotación, cartera traspasada, revisión resuelta y entrega de caja pendiente', function () {
        $gestor = comInterno($this->empresa);
        $volante = comInterno($this->empresa);
        $entrante = comInterno($this->empresa);
        $coordinadora = comInterno($this->empresa);
        $escucha = app(NotificarOperacionGestor::class);

        $escucha->handle(comEvento($this->empresa, 'rutas.gestor_asignado', ['ruta_uuid' => (string) Str::uuid7(), 'ruta_clave' => 'ORI-R05', 'rol' => 'titular', 'gestor_uuid' => $gestor->uuid]));
        $escucha->handle(comEvento($this->empresa, 'rutas.cobertura_autorizada', ['cobertura_uuid' => (string) Str::uuid7(), 'ruta_uuid' => (string) Str::uuid7(),
            'gestor_volante_uuid' => $volante->uuid, 'desde' => '2026-12-12T14:00:00+00:00', 'hasta' => null]));
        $escucha->handle(comEvento($this->empresa, 'rutas.rotacion_ejecutada', ['movimientos' => [
            ['ruta_uuid' => (string) Str::uuid7(), 'ruta_clave' => 'ORI-R07', 'gestor_saliente_uuid' => $gestor->uuid, 'gestor_entrante_uuid' => $entrante->uuid],
        ]]));
        $escucha->handle(comEvento($this->empresa, 'creditos.cartera_traspasada', ['traspaso_uuid' => (string) Str::uuid7(), 'folio' => 'TC-000045',
            'destino_usuario_id' => $gestor->id, 'procesados' => 25]));
        $escucha->handle(comEvento($this->empresa, 'sincronizacion.revision_resuelta', ['operacion_uuid' => (string) Str::uuid7(), 'tipo' => 'pago', 'gestor_uuid' => $gestor->uuid]));
        $pendiente = comEvento($this->empresa, 'caja.entrega_pendiente', ['entrega' => (string) Str::uuid7(), 'caja' => (string) Str::uuid7(),
            'monto' => '12500.00', 'minutos' => 30, 'destinatarios' => [$gestor->uuid, $coordinadora->uuid]]);
        $escucha->handle($pendiente);
        $escucha->handle($pendiente); // el mismo evento dos veces: una sola notificación por destinatario

        $titulos = Notificacion::query()->orderBy('id')->get()->map(fn (Notificacion $n) => [$n->usuario_id, $n->titulo])->all();
        expect($titulos)->toBe([
            [$gestor->id, 'Nueva ruta asignada'],
            [$volante->id, 'Cobertura de ruta autorizada'],
            [$entrante->id, 'Nueva ruta asignada'],
            [$gestor->id, 'Cartera traspasada'],
            [$gestor->id, 'Operación revisada'],
            [$gestor->id, 'Entrega de efectivo pendiente'],
            [$coordinadora->id, 'Entrega de efectivo pendiente'],
        ]);

        $cartera = Notificacion::query()->where('titulo', 'Cartera traspasada')->sole();
        $cobertura = Notificacion::query()->where('usuario_id', $volante->id)->sole();
        $caja = Notificacion::query()->where('usuario_id', $coordinadora->id)->sole();
        expect($cartera->cuerpo)->toContain('25 créditos')
            ->and($cobertura->cuerpo)->toContain('12/12/2026')
            ->and($caja->cuerpo)->toContain('$12,500.00')->and($caja->prioridad->value)->toBe('alta')
            ->and($caja->datos['pantalla'])->toBe('entrega_caja')
            ->and(app(ResolutorDestinoApp::class)->resolver($caja->datos, AppMovil::Gestor)['destino'])->toBe('entrega_caja');
    });

    it('la promesa solo se avisa al gestor el día que vence', function () {
        $escucha = app(NotificarOperacionGestor::class);
        $escucha->handle(comEvento($this->empresa, 'cobranza.recordatorio_promesa', [
            'promesa_uuid' => (string) Str::uuid7(), 'credito_uuid' => (string) Str::uuid7(), 'monto' => '500.00',
            'fecha_compromiso' => CarbonImmutable::now()->addDays(2)->toDateString(),
        ]));

        expect(Notificacion::query()->count())->toBe(0);
    });
});
