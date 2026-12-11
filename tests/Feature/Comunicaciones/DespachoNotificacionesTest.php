<?php

use App\Dominios\Comunicaciones\Datos\ContenidoNotificacion;
use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Servicios\ConfiguracionComunicaciones;
use App\Dominios\Comunicaciones\Servicios\ProcesadorEnvios;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Dominios\Comunicaciones\Servicios\ServicioPreferencias;
use App\Dominios\Comunicaciones\Trabajos\EnviarNotificacion;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    Http::preventStrayRequests();
    Mail::fake();
    $this->empresa = comEmpresa();
    $this->servicio = app(ServicioNotificaciones::class);
});

function comEstados(Notificacion $n): array
{
    return EnvioNotificacion::query()->where('notificacion_id', $n->id)->orderBy('id')->get()
        ->mapWithKeys(fn (EnvioNotificacion $e) => [$e->canal->value => $e->estado->value.($e->motivo_descarte ? ':'.$e->motivo_descarte : '')])->all();
}

describe('idempotencia', function () {
    it('la misma clave para el mismo destinatario crea una sola notificación y un envío por canal', function () {
        Queue::fake();
        $usuario = comInterno($this->empresa);
        $canales = [CanalNotificacion::Push, CanalNotificacion::Email, CanalNotificacion::InApp];

        $primero = $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], $canales, 'evento:abc');
        $segundo = $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], $canales, 'evento:abc');

        expect($primero->duplicada)->toBeFalse()
            ->and($segundo->duplicada)->toBeTrue()
            ->and($segundo->notificacion->id)->toBe($primero->notificacion->id)
            ->and(Notificacion::query()->count())->toBe(1)
            ->and(EnvioNotificacion::query()->count())->toBe(3)
            ->and($segundo->estadosPorCanal)->toBe(['push' => 'pendiente', 'email' => 'pendiente', 'in_app' => 'enviado']);
        Queue::assertPushed(EnviarNotificacion::class, 2);
        Queue::assertPushedOn('notificaciones', EnviarNotificacion::class);
    });

    it('la unicidad de la clave de envío está reforzada en la base de datos', function () {
        Queue::fake();
        $usuario = comInterno($this->empresa);
        $r = $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::InApp], 'evento:unico');
        $envio = EnvioNotificacion::query()->firstOrFail();

        expect(fn () => DB::transaction(fn () => EnvioNotificacion::query()->create([
            'notificacion_id' => $r->notificacion->id, 'canal' => 'push', 'proveedor' => 'fcm', 'estado' => 'pendiente',
            'cuerpo' => 'x', 'clave_idempotencia' => $envio->clave_idempotencia,
        ])))->toThrow(UniqueConstraintViolationException::class);
    });

    it('un proceso de entrega repetido no reenvía un envío ya enviado', function () {
        Queue::fake();
        $usuario = comInterno($this->empresa);
        $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Email], 'evento:correo');
        $envio = EnvioNotificacion::query()->firstOrFail();

        $procesador = app(ProcesadorEnvios::class);
        $procesador->procesar($envio->id);
        $procesador->procesar($envio->id);

        Mail::assertSentCount(1);
        expect($envio->fresh()->estado->value)->toBe('enviado')->and($envio->fresh()->intentos)->toBe(1);
    });
});

describe('preferencias y categorías obligatorias', function () {
    it('respeta el opt-out por categoría y canal, pero no permite desactivar categorías obligatorias', function () {
        Queue::fake();
        $usuario = comInterno($this->empresa);
        $prefs = app(ServicioPreferencias::class);
        $prefs->actualizar($usuario->id, [['categoria' => 'cuenta', 'canal' => 'push', 'habilitado' => false]]);

        $r = $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push, CanalNotificacion::InApp], 'k1');
        expect(comEstados($r->notificacion))->toBe(['push' => 'descartado:preferencia', 'in_app' => 'enviado']);

        expect(fn () => $prefs->actualizar($usuario->id, [['categoria' => 'transaccional', 'canal' => 'email', 'habilitado' => false]]))
            ->toThrow(ErrorComunicaciones::class);

        // Aun con una fila forzada, la categoría obligatoria se entrega (y la BD lo impide con CHECK).
        expect(fn () => DB::transaction(fn () => DB::table('preferencias_notificacion')->insert([
            'empresa_id' => $this->empresa->id, 'usuario_id' => $usuario->id, 'categoria' => 'seguridad', 'canal' => 'push', 'habilitado' => false,
        ])))->toThrow(QueryException::class);
        expect($prefs->habilitado($usuario->id, CategoriaNotificacion::Transaccional, CanalNotificacion::Email))->toBeTrue();
    });
});

describe('consentimiento', function () {
    it('los recordatorios a clientes exigen consentimiento de comunicaciones; los recibos no', function () {
        Queue::fake();
        [$sinConsentimiento] = comCliente($this->empresa);
        [$conConsentimiento] = comCliente($this->empresa, ['comunicaciones']);
        $canales = [CanalNotificacion::Email, CanalNotificacion::Push, CanalNotificacion::InApp];

        $a = $this->servicio->notificar(DestinatarioNotificacion::persona($sinConsentimiento->id), 'recordatorio_pago', [], $canales, 'rec:1');
        $b = $this->servicio->notificar(DestinatarioNotificacion::persona($conConsentimiento->id), 'recordatorio_pago', [], $canales, 'rec:1');
        $c = $this->servicio->notificar(DestinatarioNotificacion::persona($sinConsentimiento->id), 'recibo_pago', [], $canales, 'pago:1');

        expect(comEstados($a->notificacion))->toBe(['email' => 'descartado:sin_consentimiento', 'push' => 'descartado:sin_consentimiento', 'in_app' => 'descartado:sin_consentimiento'])
            ->and(comEstados($b->notificacion))->toBe(['email' => 'pendiente', 'push' => 'pendiente', 'in_app' => 'enviado'])
            ->and(comEstados($c->notificacion))->toBe(['email' => 'pendiente', 'push' => 'pendiente', 'in_app' => 'enviado'])
            ->and($a->notificacion->visible_en_bandeja)->toBeFalse();
    });

    it('un consentimiento revocado deja de ser válido', function () {
        Queue::fake();
        [$persona] = comCliente($this->empresa, ['comunicaciones']);
        enEmpresa($this->empresa, fn () => Consentimiento::query()->where('persona_id', $persona->id)->update(['revocado_en' => now()->subMinute()]));

        $r = $this->servicio->notificar(DestinatarioNotificacion::persona($persona->id), 'recordatorio_pago', [], [CanalNotificacion::Email], 'rec:rev');

        expect(comEstados($r->notificacion))->toBe(['email' => 'descartado:sin_consentimiento']);
    });

    it('sin usuario de app, push y bandeja se descartan y el correo sí sale', function () {
        [$persona] = comCliente($this->empresa, ['comunicaciones'], conUsuario: false);

        $r = $this->servicio->notificar(DestinatarioNotificacion::persona($persona->id), 'recibo_pago', [], [CanalNotificacion::Push, CanalNotificacion::InApp, CanalNotificacion::Email], 'pago:x');

        expect(comEstados($r->notificacion))->toBe(['push' => 'descartado:sin_usuario', 'in_app' => 'descartado:sin_usuario', 'email' => 'enviado']);
    });
});

describe('horario de silencio', function () {
    afterEach(fn () => CarbonImmutable::setTestNow());

    it('difiere push y correo hasta el fin del silencio de la empresa (su zona horaria); la bandeja es inmediata', function () {
        Queue::fake();
        app(ConfiguracionComunicaciones::class)->guardarGenerales($this->empresa->id, ['silencio_inicio' => '21:00', 'silencio_fin' => '08:00'], null);
        $usuario = comInterno($this->empresa);
        // 22:30 en Ciudad de México = 04:30 UTC del día siguiente.
        $this->travelTo(CarbonImmutable::parse('2026-12-11 22:30', 'America/Mexico_City'));

        $r = $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push, CanalNotificacion::InApp], 'silencio:1');
        $push = EnvioNotificacion::query()->where('canal', 'push')->firstOrFail();

        expect($r->estadosPorCanal)->toBe(['push' => 'pendiente', 'in_app' => 'enviado'])
            ->and($push->programado_para?->utc()->toIso8601String())->toBe('2026-12-12T14:00:00+00:00');
        Queue::assertPushed(EnviarNotificacion::class, fn ($job) => $job->delay instanceof DateTimeInterface
            && CarbonImmutable::instance($job->delay)->utc()->toIso8601String() === '2026-12-12T14:00:00+00:00');

        // Antes del fin del silencio el procesador no entrega; después sí lo procesa.
        $procesador = app(ProcesadorEnvios::class);
        expect($procesador->procesar($push->id))->toBeGreaterThan(0)->and($push->fresh()->estado->value)->toBe('pendiente');

        $this->travelTo(CarbonImmutable::parse('2026-12-12 08:01', 'America/Mexico_City'));
        expect($procesador->procesar($push->id))->toBeNull()
            ->and($push->fresh()->estado->value)->toBe('descartado')
            ->and($push->fresh()->motivo_descarte)->toBe('sin_dispositivos');
    });

    it('el horario personal reemplaza al de la empresa y las alertas operativas no se difieren', function () {
        Queue::fake();
        app(ConfiguracionComunicaciones::class)->guardarGenerales($this->empresa->id, ['silencio_inicio' => '21:00', 'silencio_fin' => '08:00'], null);
        $usuario = comInterno($this->empresa);
        app(ServicioPreferencias::class)->actualizar($usuario->id, [], ['inicio' => '13:00', 'fin' => '15:00']);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 22:30', 'America/Mexico_City'));

        $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'personal:1');
        expect(EnvioNotificacion::query()->latest('id')->firstOrFail()->programado_para)->toBeNull();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 14:00', 'America/Mexico_City'));
        $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::Push], 'personal:2');
        expect(EnvioNotificacion::query()->latest('id')->firstOrFail()->programado_para?->setTimezone('America/Mexico_City')->format('H:i'))->toBe('15:00');

        $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), new ContenidoNotificacion('Alerta', 'Fuera de ruta', CategoriaNotificacion::AlertaOperativa), [], [CanalNotificacion::Push], 'alerta:1');
        expect(EnvioNotificacion::query()->latest('id')->firstOrFail()->programado_para)->toBeNull();
    });
});

describe('aislamiento multiempresa', function () {
    it('no notifica a usuarios ni personas de otra empresa', function () {
        $otra = comEmpresa();
        $ajeno = comInterno($otra);
        [$personaAjena] = comCliente($otra);

        app(ContextoEmpresa::class)->establecer($this->empresa->id);

        expect(fn () => $this->servicio->notificar(DestinatarioNotificacion::usuario($ajeno->id), 'bienvenida_app', [], [CanalNotificacion::InApp], 'x'))
            ->toThrow(ErrorComunicaciones::class)
            ->and(fn () => $this->servicio->notificar(DestinatarioNotificacion::persona($personaAjena->id), 'recibo_pago', [], [CanalNotificacion::Email], 'y'))
            ->toThrow(ErrorComunicaciones::class);
    });

    it('las notificaciones de una empresa no son visibles desde otra', function () {
        Queue::fake();
        $usuario = comInterno($this->empresa);
        $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'bienvenida_app', [], [CanalNotificacion::InApp], 'iso:1');
        $otra = comEmpresa();

        expect(enEmpresa($otra, fn () => Notificacion::query()->count()))->toBe(0)
            ->and(enEmpresa($this->empresa, fn () => Notificacion::query()->count()))->toBe(1);
    });
});

it('rechaza una clave de plantilla inexistente', function () {
    $usuario = comInterno($this->empresa);

    expect(fn () => $this->servicio->notificar(DestinatarioNotificacion::usuario($usuario->id), 'no_existe', [], [CanalNotificacion::InApp], 'z'))
        ->toThrow(ErrorComunicaciones::class);
});

it('aplica el límite de envío por empresa y proveedor sin consumir intentos', function () {
    Queue::fake();
    RateLimiter::clear("comunicaciones:{$this->empresa->id}:smtp");
    app(ConfiguracionComunicaciones::class)->guardarGenerales($this->empresa->id, ['limite_email_por_minuto' => 1], null);
    $a = comInterno($this->empresa);
    $b = comInterno($this->empresa);
    $this->servicio->notificar(DestinatarioNotificacion::usuario($a->id), 'bienvenida_app', [], [CanalNotificacion::Email], 'lim:a');
    $this->servicio->notificar(DestinatarioNotificacion::usuario($b->id), 'bienvenida_app', [], [CanalNotificacion::Email], 'lim:b');
    [$primero, $segundo] = EnvioNotificacion::query()->orderBy('id')->get()->all();

    $procesador = app(ProcesadorEnvios::class);
    expect($procesador->procesar($primero->id))->toBeNull()
        ->and($procesador->procesar($segundo->id))->toBeGreaterThan(0)
        ->and($segundo->fresh()->estado->value)->toBe('pendiente')
        ->and($segundo->fresh()->intentos)->toBe(0);
    Mail::assertSentCount(1);
});
