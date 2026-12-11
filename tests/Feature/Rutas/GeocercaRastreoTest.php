<?php

use App\Dominios\Organizacion\Acciones\GuardarGeocerca;
use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Modelos\AlertaGeocerca;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Servicios\ServicioJornadas;
use App\Dominios\Rutas\Servicios\ServicioRastreo;
use App\Dominios\Rutas\Servicios\ServicioRutas;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/escenario.php';

/*
 * Evaluación de puntos contra el corredor de la ruta (radio 50 m, tolerancia 30 m) y máquina de estado
 * de alertas. Distancias esperadas calculadas a mano en Soporte/escenario.php (1° lat en el ecuador
 * = 110 574.3 m; 1° lng = 111 319.5 m).
 */

beforeEach(function () {
    ['empresa' => $this->empresa, 'sucursal' => $this->sucursal, 'gestor' => $this->gestor, 'ruta' => $this->ruta] = terEscenario();
    $this->jornada = terIniciarJornada($this->gestor, $this->ruta);
});

function terEnviar(JornadaCampo $jornada, array $puntos): array
{
    // El servidor recibe el lote justo después del último punto capturado (rechaza fechas futuras).
    $ultimo = collect($puntos)->map(fn ($p) => CarbonImmutable::parse($p['capturado_en']))->max();
    CarbonImmutable::setTestNow($ultimo->addSeconds(5));

    return app(ServicioRastreo::class)->ingestar($jornada, $puntos, null, null);
}

/** @return list<object> */
function terPuntosGuardados(JornadaCampo $jornada): array
{
    return DB::select('SELECT estado_geocerca, distancia_area_metros::float AS d, salto_imposible FROM puntos_rastreo WHERE jornada_id = ? ORDER BY capturado_en', [$jornada->id]);
}

/** @return list<array<string, mixed>> */
function terEventos(string $tipo): array
{
    return array_map(fn ($f) => json_decode($f->carga, true), DB::select('SELECT carga FROM eventos_outbox WHERE tipo = ? ORDER BY id', [$tipo]));
}

it('clasifica puntos dentro/fuera del corredor con tolerancia + precisión y marca baja precisión', function () {
    terEnviar($this->jornada, [
        terPunto(0.0005, 1, 10),   // 55.29 m del trayecto → 5.29 m fuera del corredor ≤ 30 + 10 → dentro
        terPunto(0.0009, 2, 10),   // 99.52 m → 49.52 m > 30 + 10 = 40 → fuera
        terPunto(0.0009, 3, 25),   // 49.52 m ≤ 30 + 25 = 55 → dentro (incertidumbre GPS)
        terPunto(0.0012, 4, 150),  // precisión 150 > umbral 100 → baja_precision (82.69 m fuera, se guarda)
    ]);

    $p = terPuntosGuardados($this->jornada);

    expect(array_column($p, 'estado_geocerca'))->toBe(['dentro', 'fuera', 'dentro', 'baja_precision'])
        ->and($p[0]->d)->toEqualWithDelta(5.29, 0.1)
        ->and($p[1]->d)->toEqualWithDelta(49.52, 0.1)
        ->and($p[3]->d)->toEqualWithDelta(82.69, 0.1)
        ->and(AlertaGeocerca::query()->count())->toBe(0);
});

it('evalúa contra una geocerca circular de la ruta (sin corredor)', function () {
    $geocerca = app(GuardarGeocerca::class)->ejecutar(null, ['nombre' => 'Zona', 'tipo' => 'circulo', 'latitud' => 0.0, 'longitud' => TER_LNG, 'radio_metros' => 100]);
    $ruta = app(ServicioRutas::class)->guardar(null, [
        'clave' => 'R-CIRC', 'nombre' => 'Circular', 'sucursal_id' => $this->sucursal->id, 'dias_operacion' => [1, 2, 3, 4, 5, 6, 7],
        'tolerancia_metros' => 30, 'geocerca_id' => $geocerca->id,
    ], $this->gestor);
    $gestor = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal);
    app(ServicioRutas::class)->asignarGestor($ruta, RolAsignacionRuta::Titular, $gestor, $this->gestor);
    $jornada = terIniciarJornada($gestor, $ruta->refresh());

    // Δlat 0.0012° = 132.69 m del centro → 32.69 m fuera del círculo de 100 m.
    terEnviar($jornada, [terPunto(0.0012, 1, 0), terPunto(0.0012, 2, 5)]);
    $p = terPuntosGuardados($jornada);

    expect($p[0]->estado_geocerca)->toBe('fuera')   // 32.69 > 30 + 0
        ->and($p[1]->estado_geocerca)->toBe('dentro') // 32.69 ≤ 30 + 5
        ->and($p[0]->d)->toEqualWithDelta(32.69, 0.2);
});

it('alerta solo tras N puntos fuera sostenidos, una sola por excursión, y la cierra al volver', function () {
    // 0.0020° = 221.15 m del trayecto → 171.15 m fuera del corredor (> 40).
    terEnviar($this->jornada, [terPunto(0.0002, 1), terPunto(0.0020, 2), terPunto(0.0020, 3)]);
    expect(AlertaGeocerca::query()->count())->toBe(0)
        ->and($this->jornada->refresh()->puntos_fuera_consecutivos)->toBe(2);

    terEnviar($this->jornada, [terPunto(0.0020, 4), terPunto(0.0020, 5), terPunto(0.0020, 6)]);
    $alerta = AlertaGeocerca::query()->sole();

    expect($alerta->tipo->value)->toBe('fuera_de_ruta')
        ->and($alerta->estado->value)->toBe('abierta')
        ->and($alerta->puntos_fuera)->toBe(5)
        ->and((float) $alerta->distancia_metros)->toEqualWithDelta(171.15, 0.2)
        ->and((float) $alerta->tolerancia_aplicada_metros)->toBe(40.0)
        ->and($this->jornada->refresh()->estado_geocerca->value)->toBe('fuera');

    terEnviar($this->jornada, [terPunto(0.0001, 7)]);
    $alerta->refresh();

    expect($alerta->estado->value)->toBe('cerrada')
        ->and($alerta->motivo_cierre)->toBe('regreso_a_ruta')
        ->and(terEventos('rutas.alerta_fuera_de_ruta'))->toHaveCount(1)
        ->and(terEventos('rutas.alerta_cerrada'))->toHaveCount(1);

    // Nueva excursión ⇒ nueva alerta.
    terEnviar($this->jornada, [terPunto(0.0020, 8), terPunto(0.0020, 9), terPunto(0.0020, 10)]);
    expect(AlertaGeocerca::query()->count())->toBe(2)
        ->and(terEventos('rutas.alerta_fuera_de_ruta'))->toHaveCount(2);
});

it('los puntos de baja precisión no disparan ni interrumpen la cuenta de puntos fuera', function () {
    terEnviar($this->jornada, [
        terPunto(0.0020, 1), terPunto(0.0001, 2, 300), terPunto(0.0020, 3), terPunto(0.0030, 4, 500),
    ]);
    expect(AlertaGeocerca::query()->count())->toBe(0);

    terEnviar($this->jornada, [terPunto(0.0020, 5)]);
    expect(AlertaGeocerca::query()->count())->toBe(1);
});

it('alerta también por M minutos sostenidos fuera aunque no se alcancen N puntos', function () {
    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'rutas.geocerca.puntos_consecutivos', TipoConfiguracion::Entero, 10);

    terEnviar($this->jornada, [terPunto(0.0020, 1), terPunto(0.0020, 4)]);
    expect(AlertaGeocerca::query()->count())->toBe(0); // 3 min < 5

    terEnviar($this->jornada, [terPunto(0.0020, 6.5)]); // 5.5 min ≥ 5 con 3 puntos
    expect(AlertaGeocerca::query()->count())->toBe(1);
});

it('notifica al gestor y a supervisor/gerente de la sucursal resueltos por asignaciones organizacionales', function () {
    $rolSupervisor = crearRolConPermisos($this->empresa, ['rutas.alerta.ver'], 'supervisor');
    $rolGerente = crearRolConPermisos($this->empresa, ['rutas.alerta.ver'], 'gerente_sucursal');
    $rolCajero = crearRolConPermisos($this->empresa, ['rutas.alerta.ver'], 'cajero');

    $supervisor = User::factory()->create();
    asignarAmbito($supervisor, $this->empresa, $this->sucursal, $rolSupervisor);
    $gerente = User::factory()->create();
    asignarAmbito($gerente, $this->empresa, $this->sucursal, $rolGerente);
    $cajero = User::factory()->create();
    asignarAmbito($cajero, $this->empresa, $this->sucursal, $rolCajero);
    $otraSucursal = Sucursal::factory()->create();
    $supervisorAjeno = User::factory()->create();
    asignarAmbito($supervisorAjeno, $this->empresa, $otraSucursal, $rolSupervisor);
    $bloqueado = User::factory()->create(['bloqueado_en' => now()]);
    asignarAmbito($bloqueado, $this->empresa, $this->sucursal, $rolSupervisor);

    terEnviar($this->jornada, [terPunto(0.0020, 1), terPunto(0.0020, 2), terPunto(0.0020, 3)]);

    $evento = terEventos('rutas.alerta_fuera_de_ruta')[0];
    $esperados = collect([$supervisor->uuid, $gerente->uuid])->sort()->values()->all();

    expect($evento['destinatarios']['gestor'])->toBe([$this->gestor->uuid])
        ->and($evento['destinatarios']['supervisores'])->toBe($esperados)
        ->and($evento['mensajes']['gestor'])->toBe('Estás fuera de tu ruta permitida.')
        ->and($evento['ruta']['uuid'])->toBe($this->ruta->uuid)
        ->and($evento['jornada_uuid'])->toBe($this->jornada->uuid)
        ->and($evento['distancia_fuera_metros'])->toBeString()
        ->and($evento['version'])->toBe(1)
        ->and($evento)->toHaveKeys(['alerta_uuid', 'empresa_uuid', 'sucursal_uuid', 'ubicacion', 'ocurrido_en', 'fuera_desde']);
});

it('sin supervisores asignados avisa al responsable de la sucursal', function () {
    $responsable = User::factory()->create();
    $this->sucursal->forceFill(['responsable_usuario_id' => $responsable->id])->save();

    terEnviar($this->jornada, [terPunto(0.0020, 1), terPunto(0.0020, 2), terPunto(0.0020, 3)]);

    expect(terEventos('rutas.alerta_fuera_de_ruta')[0]['destinatarios']['supervisores'])->toBe([$responsable->uuid]);
});

it('marca saltos de velocidad imposible y ubicación simulada (una alerta por tipo con ocurrencias)', function () {
    // Δlng 0.1° en el ecuador ≈ 11 119.5 m (esfera) en 60 s ⇒ ≈ 185 m/s > 55.6 m/s (200 km/h).
    terEnviar($this->jornada, [
        terPunto(0.0, 1),
        terPunto(0.0, 2, 10, ['longitud' => TER_LNG + 0.1]),
        terPunto(0.0001, 3, 10, ['simulada' => true]),
        terPunto(0.0001, 4, 10, ['simulada' => true]),
    ]);

    $p = terPuntosGuardados($this->jornada);
    $velocidad = AlertaGeocerca::query()->where('tipo', 'velocidad_imposible')->first();
    $simulada = AlertaGeocerca::query()->where('tipo', 'ubicacion_simulada')->sole();

    expect($p[1]->salto_imposible)->toBeTrue()
        ->and($p[0]->salto_imposible)->toBeFalse()
        ->and($velocidad)->not->toBeNull()
        ->and((float) $velocidad->detalles['primera']['velocidad_calculada_mps'])->toEqualWithDelta(184.99, 0.5)
        ->and($simulada->ocurrencias)->toBe(2)
        ->and(collect(terEventos('rutas.inconsistencia_detectada'))->pluck('tipo')->sort()->values()->all())
        ->toBe(['ubicacion_simulada', 'velocidad_imposible']);
});

it('detecta inactividad prolongada durante la jornada', function () {
    terEnviar($this->jornada, [terPunto(0.0, 1), terPunto(0.0, 46)]);

    $alerta = AlertaGeocerca::query()->where('tipo', 'inactividad')->sole();

    expect($alerta->detalles['primera']['minutos'])->toBe(45);
});

it('al cerrar calcula distancia (ST_Length), tiempo activo y cierra la alerta abierta', function () {
    // Cuatro puntos sobre el ecuador separados 0.001° de longitud = 111.32 m ⇒ 333.96 m.
    terEnviar($this->jornada, [
        terPunto(0.0, 0, 5, ['longitud' => -78.500]),
        terPunto(0.0, 1, 5, ['longitud' => -78.499]),
        terPunto(0.0, 2, 300, ['longitud' => -78.480]), // baja precisión: excluido de la distancia
        terPunto(0.0, 3, 5, ['longitud' => -78.498]),
        terPunto(0.0, 4, 5, ['longitud' => -78.497]),
    ]);

    $cerrada = app(ServicioJornadas::class)->cerrar($this->jornada, $this->gestor);

    expect((float) $cerrada->distancia_recorrida_metros)->toEqualWithDelta(333.96, 0.05)
        ->and($cerrada->tiempo_activo_segundos)->toBe(240)
        ->and($cerrada->visitas_realizadas)->toBe(0)
        ->and($cerrada->estado->value)->toBe('cerrada')
        ->and(terEventos('rutas.jornada_cerrada'))->toHaveCount(1);
});

it('cerrar la jornada estando fuera cierra la alerta con motivo jornada_cerrada', function () {
    terEnviar($this->jornada, [terPunto(0.0020, 1), terPunto(0.0020, 2), terPunto(0.0020, 3)]);

    app(ServicioJornadas::class)->cerrar($this->jornada, $this->gestor);

    $alerta = AlertaGeocerca::query()->sole();
    expect($alerta->estado->value)->toBe('cerrada')
        ->and($alerta->motivo_cierre)->toBe('jornada_cerrada')
        ->and(terEventos('rutas.alerta_cerrada')[0]['motivo_cierre'])->toBe('jornada_cerrada');
});
