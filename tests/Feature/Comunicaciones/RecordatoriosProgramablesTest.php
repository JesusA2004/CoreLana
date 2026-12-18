<?php

use App\Dominios\Comunicaciones\Correo\CorreoNotificacion;
use App\Dominios\Comunicaciones\Enums\Periodicidad;
use App\Dominios\Comunicaciones\Modelos\EjecucionRecordatorio;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Modelos\ProgramacionRecordatorio;
use App\Dominios\Comunicaciones\Servicios\MotorRecordatorios;
use App\Dominios\Comunicaciones\Servicios\PlanificadorRecordatorios;
use App\Dominios\Comunicaciones\Trabajos\ProcesarEjecucionRecordatorio;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    // Reloj fijo ANTES de crear clientes: los consentimientos se otorgan antes de las corridas del 11/12/2026
    // (sin esto la prueba dependía de la fecha real de ejecución).
    $this->travelTo(CarbonImmutable::parse('2026-12-10 08:00', 'America/Mexico_City'));
    Http::preventStrayRequests();
    Mail::fake();
    $this->empresa = comEmpresa(['zona_horaria' => 'America/Mexico_City']);
    $this->creador = comInterno($this->empresa);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function comProgramacion(array $atributos = []): ProgramacionRecordatorio
{
    return ProgramacionRecordatorio::query()->create($atributos + [
        'nombre' => 'Recordatorio 3 días antes',
        'activa' => true,
        'plantilla_clave' => 'recordatorio_pago',
        'canales' => ['in_app', 'email'],
        'audiencia' => ['dias_antes_vencimiento' => [3]],
        'periodicidad' => Periodicidad::Diaria,
        'hora' => '09:00:00',
        'ventana_inicio' => '08:00:00',
        'ventana_fin' => '20:00:00',
        'limite_por_cliente_dia' => 1,
        'vigente_desde' => '2026-01-01',
    ]);
}

describe('evaluación de vencimiento por zona horaria', function () {
    it('calcula la ocurrencia en la hora local de la empresa y respeta la ventana', function () {
        $planificador = app(PlanificadorRecordatorios::class);
        $p = comProgramacion();
        $zona = 'America/Mexico_City';

        // 14:59 UTC = 08:59 CDMX: todavía no.
        expect($planificador->ocurrenciaPendiente($p, CarbonImmutable::parse('2026-12-11 14:59:00', 'UTC'), $zona))->toBeNull();
        // 15:00 UTC = 09:00 CDMX: toca (instante en UTC).
        expect($planificador->ocurrenciaPendiente($p, CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'), $zona)?->toIso8601String())->toBe('2026-12-11T15:00:00+00:00');
        // Recuperación dentro de la ventana (planificador caído).
        expect($planificador->ocurrenciaPendiente($p, CarbonImmutable::parse('2026-12-11 19:30:00', 'UTC'), $zona))->not->toBeNull();
        // 02:30 UTC del 12 = 20:30 del 11 en CDMX: ventana cerrada.
        expect($planificador->ocurrenciaPendiente($p, CarbonImmutable::parse('2026-12-12 02:30:00', 'UTC'), $zona))->toBeNull();
        // Con otra zona horaria, la misma hora UTC no corresponde.
        expect($planificador->ocurrenciaPendiente($p, CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'), 'Asia/Tokyo'))->toBeNull();
    });

    it('semanal y mensual (día 31 en mes corto = último día), pausa y vigencia', function () {
        $planificador = app(PlanificadorRecordatorios::class);
        $zona = 'America/Mexico_City';
        $semanal = comProgramacion(['periodicidad' => Periodicidad::Semanal, 'dia_semana' => 5]); // viernes
        $mensual = comProgramacion(['periodicidad' => Periodicidad::Mensual, 'dia_mes' => 31]);
        $viernes = CarbonImmutable::parse('2026-12-11 10:00', $zona);

        expect($planificador->ocurrenciaPendiente($semanal, $viernes, $zona))->not->toBeNull()
            ->and($planificador->ocurrenciaPendiente($semanal, $viernes->addDay(), $zona))->toBeNull()
            ->and($planificador->ocurrenciaPendiente($mensual, CarbonImmutable::parse('2027-02-28 10:00', $zona), $zona))->not->toBeNull()
            ->and($planificador->ocurrenciaPendiente($mensual, CarbonImmutable::parse('2027-02-27 10:00', $zona), $zona))->toBeNull();

        $semanal->forceFill(['pausada_en' => now(), 'activa' => false])->save();
        $vencida = comProgramacion(['vigente_hasta' => '2026-12-10']);
        expect($planificador->ocurrenciaPendiente($semanal, $viernes, $zona))->toBeNull()
            ->and($planificador->ocurrenciaPendiente($vencida, $viernes, $zona))->toBeNull();
    });
});

describe('corrida del comando', function () {
    it('filtra la audiencia, exige consentimiento, aplica el límite diario por cliente y no duplica al correr dos veces', function () {
        $sucursal = Sucursal::factory()->create();
        $p = comProgramacion(['audiencia' => ['dias_antes_vencimiento' => [3], 'sucursales' => [$sucursal->uuid]], 'limite_por_cliente_dia' => 1]);
        [$ana] = comCliente($this->empresa, ['comunicaciones'], 'ana@example.com', nombre: 'Ana');
        [$beto] = comCliente($this->empresa, ['comunicaciones'], 'beto@example.com', nombre: 'Beto');
        [$sinConsentimiento] = comCliente($this->empresa, [], 'carla@example.com', nombre: 'Carla');
        $falsa = comCuotasFalsas([
            comCuota($ana, '2026-12-14', ['sucursalUuid' => $sucursal->uuid]),
            comCuota($ana, '2026-12-14', ['sucursalUuid' => $sucursal->uuid]),          // 2ª cuota de Ana: límite 1/día
            comCuota($beto, '2026-12-14', ['sucursalUuid' => $sucursal->uuid]),
            comCuota($beto, '2026-12-15', ['sucursalUuid' => $sucursal->uuid]),         // fuera de "3 días antes"
            comCuota($beto, '2026-12-14', ['sucursalUuid' => 'otra-sucursal']),        // otra sucursal
            comCuota($sinConsentimiento, '2026-12-14', ['sucursalUuid' => $sucursal->uuid]),
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-11 09:05', 'America/Mexico_City'));
        $this->artisan('corelana:recordatorios:ejecutar')->assertSuccessful();
        $this->artisan('corelana:recordatorios:ejecutar')->assertSuccessful();

        $ejecucion = EjecucionRecordatorio::query()->sole();
        expect($ejecucion->estado->value)->toBe('completada')
            ->and($ejecucion->programada_para->utc()->toIso8601String())->toBe('2026-12-11T15:00:00+00:00')
            ->and($ejecucion->only(['candidatos', 'encoladas', 'omitidas_filtro', 'omitidas_limite', 'omitidas_consentimiento', 'errores']))
            ->toBe(['candidatos' => 6, 'encoladas' => 2, 'omitidas_filtro' => 2, 'omitidas_limite' => 1, 'omitidas_consentimiento' => 1, 'errores' => 0])
            ->and($falsa->llamadas)->toHaveCount(1)
            ->and($falsa->llamadas[0]['fecha'])->toBe('2026-12-11')
            ->and($falsa->llamadas[0]['empresa'])->toBe($this->empresa->id)
            ->and($falsa->llamadas[0]['filtro']->sucursales)->toBe([$sucursal->uuid]);

        expect(Notificacion::query()->where('programacion_id', $p->id)->pluck('persona_id')->sort()->values()->all())->toBe(collect([$ana->id, $beto->id])->sort()->values()->all());
        Mail::assertSentCount(2);
        expect(Notificacion::query()->where('persona_id', $ana->id)->value('cuerpo'))->toContain('$1,250.50')->toContain('14/12/2026')->toContain('CR-000123');
    });

    it('dos servidores que reclaman la misma ocurrencia: solo uno la procesa', function () {
        Queue::fake();
        comProgramacion();
        comCuotasFalsas([]);
        $ahora = CarbonImmutable::parse('2026-12-11 09:01', 'America/Mexico_City');

        $motor = app(MotorRecordatorios::class);
        $a = $motor->evaluar($ahora);
        $b = app(MotorRecordatorios::class)->evaluar($ahora->addSeconds(30));

        expect($a + $b)->toBe(1)->and(EjecucionRecordatorio::query()->count())->toBe(1);
        Queue::assertPushed(ProcesarEjecucionRecordatorio::class, 1);

        // La BD rechaza una segunda corrida real de la misma ocurrencia.
        expect(fn () => DB::transaction(fn () => EjecucionRecordatorio::query()->create([
            'programacion_id' => ProgramacionRecordatorio::query()->value('id'), 'programada_para' => EjecucionRecordatorio::query()->value('programada_para'),
            'estado' => 'en_proceso', 'iniciada_en' => now(),
        ])))->toThrow(UniqueConstraintViolationException::class);
    });

    it('reprocesar una corrida no reenvía (idempotencia por programación + cuota + fecha)', function () {
        $p = comProgramacion(['limite_por_cliente_dia' => 5]);
        [$ana] = comCliente($this->empresa, ['comunicaciones'], 'ana@example.com');
        comCuotasFalsas([comCuota($ana, '2026-12-14', ['cuotaUuid' => 'cuota-fija'])]);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 09:05', 'America/Mexico_City'));

        $this->artisan('corelana:recordatorios:ejecutar');
        $primera = EjecucionRecordatorio::query()->sole();
        // Simula una re-entrega del job sobre una corrida nueva del mismo día (p. ej. ocurrencia recreada a mano).
        $repetida = EjecucionRecordatorio::query()->create(['programacion_id' => $p->id, 'programada_para' => $primera->programada_para->addSecond(), 'estado' => 'en_proceso', 'iniciada_en' => now()]);
        app(MotorRecordatorios::class)->ejecutar($repetida->id);

        expect(Notificacion::query()->count())->toBe(1)
            ->and($repetida->fresh()->duplicadas)->toBe(1)
            ->and($repetida->fresh()->encoladas)->toBe(0);
        Mail::assertSentCount(1);
    });

    it('no corre programaciones de otra empresa en el contexto equivocado (aislamiento)', function () {
        $otra = comEmpresa(['zona_horaria' => 'Asia/Tokyo']);
        enEmpresa($otra, fn () => comProgramacion());
        app(ContextoEmpresa::class)->establecer($this->empresa->id);
        $falsa = comCuotasFalsas([]);

        // 09:05 CDMX = 00:05 del día siguiente en Tokio: la de Tokio no toca.
        $this->travelTo(CarbonImmutable::parse('2026-12-11 09:05', 'America/Mexico_City'));
        comProgramacion();
        $this->artisan('corelana:recordatorios:ejecutar');

        expect(EjecucionRecordatorio::query()->count())->toBe(1)
            ->and(enEmpresa($otra, fn () => EjecucionRecordatorio::query()->count()))->toBe(0)
            ->and(collect($falsa->llamadas)->pluck('empresa')->all())->toBe([$this->empresa->id]);
    });

    it('sin implementación de Créditos la consulta por defecto no devuelve cuotas', function () {
        comProgramacion();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 09:05', 'America/Mexico_City'));

        $this->artisan('corelana:recordatorios:ejecutar');

        expect(EjecucionRecordatorio::query()->sole()->candidatos)->toBe(0)->and(Notificacion::query()->count())->toBe(0);
    });
});

describe('API de programaciones', function () {
    beforeEach(function () {
        $this->admin = comInterno($this->empresa, ['comunicaciones.programacion.ver', 'comunicaciones.programacion.crear', 'comunicaciones.programacion.editar',
            'comunicaciones.programacion.pausar', 'comunicaciones.programacion.reanudar', 'comunicaciones.programacion.probar', 'comunicaciones.ejecucion.ver',
            'comunicaciones.notificacion.ver_propio'], ['email' => 'admin@example.com']);
        comActuarComo($this, $this->admin, $this->empresa);
        $this->cuerpo = [
            'nombre' => 'Mora temprana', 'plantilla_clave' => 'recordatorio_pago', 'canales' => ['in_app', 'email'],
            'audiencia' => ['atraso_minimo' => 1, 'atraso_maximo' => 15, 'estados_credito' => ['vigente', 'vencido']],
            'periodicidad' => 'semanal', 'dia_semana' => 1, 'hora' => '10:00', 'ventana_inicio' => '09:00', 'ventana_fin' => '18:00',
            'limite_por_cliente_dia' => 2, 'vigente_desde' => '2026-12-01',
        ];
    });

    it('crea, edita, pausa, reanuda, prueba y lista ejecuciones', function () {
        $uuid = $this->postJson('/api/v1/comunicaciones/programaciones', $this->cuerpo)
            ->assertCreated()->assertJsonPath('data.periodicidad', 'semanal')->assertJsonPath('data.hora', '10:00')->assertJsonMissingPath('data.id')
            ->json('data.uuid');

        $this->putJson("/api/v1/comunicaciones/programaciones/{$uuid}", ['hora' => '11:30'])->assertOk()->assertJsonPath('data.hora', '11:30');
        $this->postJson("/api/v1/comunicaciones/programaciones/{$uuid}/pausar")->assertOk()->assertJsonPath('data.activa', false);
        $this->postJson("/api/v1/comunicaciones/programaciones/{$uuid}/reanudar")->assertOk()->assertJsonPath('data.activa', true)->assertJsonPath('data.pausada_en', null);

        $this->postJson("/api/v1/comunicaciones/programaciones/{$uuid}/prueba")->assertCreated()->assertJsonPath('data.es_prueba', true);
        Mail::assertSent(CorreoNotificacion::class, fn ($c) => $c->hasTo('admin@example.com'));
        $this->getJson('/api/v1/comunicaciones/notificaciones')->assertOk()->assertJsonPath('data.0.titulo', 'Recordatorio de pago');

        $this->getJson("/api/v1/comunicaciones/programaciones/{$uuid}/ejecuciones")->assertOk()->assertJsonCount(1, 'data');
        expect(DB::table('bitacoras_auditoria')->where('accion', 'like', 'comunicaciones.programacion.%')->count())->toBe(4);
    });

    it('valida plantilla, criterio temporal, ventana y referencias de audiencia', function () {
        $this->postJson('/api/v1/comunicaciones/programaciones', ['plantilla_clave' => 'no_existe'] + $this->cuerpo)->assertStatus(422);
        $this->postJson('/api/v1/comunicaciones/programaciones', ['audiencia' => ['estados_credito' => ['vigente']]] + $this->cuerpo)->assertStatus(422);
        $this->postJson('/api/v1/comunicaciones/programaciones', ['hora' => '19:00'] + $this->cuerpo)->assertStatus(422);
        $this->postJson('/api/v1/comunicaciones/programaciones', ['audiencia' => ['dias_antes_vencimiento' => [1], 'sucursales' => [(string) Str::uuid7()]]] + $this->cuerpo)->assertStatus(422);
        $this->postJson('/api/v1/comunicaciones/programaciones', ['canales' => ['fax']] + $this->cuerpo)->assertStatus(422);
        expect(ProgramacionRecordatorio::query()->count())->toBe(0);
    });
});

it('el envío de correo de un recordatorio queda registrado con destino enmascarado', function () {
    comProgramacion(['canales' => ['email']]);
    [$ana] = comCliente($this->empresa, ['comunicaciones'], 'ana.lopez@example.com');
    comCuotasFalsas([comCuota($ana, '2026-12-14')]);
    $this->travelTo(CarbonImmutable::parse('2026-12-11 09:05', 'America/Mexico_City'));

    $this->artisan('corelana:recordatorios:ejecutar');

    expect(EnvioNotificacion::query()->sole()->destino_enmascarado)->toBe('a***@example.com');
});
