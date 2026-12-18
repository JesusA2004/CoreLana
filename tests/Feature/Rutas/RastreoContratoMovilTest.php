<?php

use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Rutas\Difusion\CanalRastreoSucursal;
use App\Dominios\Rutas\Eventos\UbicacionGestorActualizada;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Permisos as P;
use App\Dominios\Rutas\Servicios\ServicioAvisoRastreo;
use App\Dominios\Rutas\Servicios\ServicioHorarioRastreo;
use App\Dominios\Rutas\Servicios\ServicioJornadas;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/escenario.php';

/*
| Contrato móvil del rastreo (adoptado de auditoria/UbicacionesTrabajo): rechazo por punto con código,
| campos opcionales, última posición, difusión en vivo con límite, ventana de jornada, cadencia y aviso.
| Reloj: 2026-12-10 16:00 UTC = 10:00 America/Mexico_City; horario de sucursal 08:00–19:00.
*/

beforeEach(function () {
    ['empresa' => $this->empresa, 'sucursal' => $this->sucursal, 'gestor' => $this->gestor, 'ruta' => $this->ruta] = terEscenario();
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    $this->actingAs($this->gestor, 'sanctum');
    Cache::flush();
});

function rcmPuntos($prueba, string $jornadaUuid, array $puntos, string $clave)
{
    return $prueba->postJson("/api/v1/rutas/jornadas/{$jornadaUuid}/puntos", ['puntos' => $puntos], ['Idempotency-Key' => $clave]);
}

it('rechaza por punto con código estable y guarda el resto del lote (incluye campos opcionales con alias)', function () {
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(10));
    $uuid = (string) Str::uuid7();

    $r = rcmPuntos($this, $jornada->uuid, [
        terPunto(0.0001, 1, 10, ['uuid' => $uuid, 'precision_metros' => null, 'precision_m' => 7.5, 'velocidad_mps' => 1.25, 'altitud_m' => 2240,
            'rumbo' => 400, 'estado_app' => 'background', 'fuente' => 'fused']),
        ['latitud' => 95, 'longitud' => TER_LNG, 'capturado_en' => '2026-12-10T16:02:00Z'],         // coordenadas_invalidas
        terPunto(0.0001, 2, 10, ['uuid' => 'no-es-uuid']),                                         // uuid_invalido
        terPunto(0.0001, 3, -4),                                                                   // precision_invalida
        terPunto(0.0001, 4, 10, ['estado_app' => 'dormida']),                                      // estado_app_invalido
        ['latitud' => 0, 'longitud' => TER_LNG, 'capturado_en' => 'ayer'],                         // fecha_invalida
        ['latitud' => 0, 'longitud' => TER_LNG, 'capturado_en' => '2026-12-09T08:00:00Z'],         // fecha_antigua (> 24 h)
        terPunto(0.0001, 12.5),                                                                    // fecha_futura (> 120 s)
        terPunto(0.0001, 1, 10, ['uuid' => $uuid]),                                                // el mismo punto dos veces: duplicado
        'no-soy-un-punto',                                                                         // punto_invalido
    ], 'm1')->assertCreated();

    expect($r->json('data.aceptados'))->toBe(1)
        ->and($r->json('data.duplicados'))->toBe(1)
        ->and(collect($r->json('data.rechazados'))->pluck('codigo', 'indice')->all())->toBe([
            1 => 'coordenadas_invalidas', 2 => 'uuid_invalido', 3 => 'precision_invalida', 4 => 'estado_app_invalido',
            5 => 'fecha_invalida', 6 => 'fecha_antigua', 7 => 'fecha_futura', 9 => 'punto_invalido',
        ])
        ->and($r->json('data.rechazados.0.motivo'))->toBe('La latitud o la longitud faltan o están fuera de rango.')
        ->and($r->json('data.intervalo_sugerido_s'))->toBe(['foreground' => 15, 'background' => 60, 'distancia_background_metros' => 50])
        ->and($r->json('data.ventana.fuente'))->toBe('horario_operacion')
        ->and($r->json('data.ventana.activa_ahora'))->toBeTrue()
        ->and($r->json('data.ventana.proximo_fin_en'))->toBe('2026-12-10T19:00:00-06:00');

    $p = DB::selectOne('SELECT huella::text h, precision_metros, velocidad, altitud, rumbo, estado_app, fuente FROM puntos_rastreo WHERE jornada_id = ?', [$jornada->id]);
    expect($p->h)->toBe($uuid)->and((string) $p->precision_metros)->toBe('7.50')->and((string) $p->velocidad)->toBe('1.25')
        ->and((string) $p->altitud)->toBe('2240.00')->and($p->rumbo)->toBeNull()
        ->and($p->estado_app)->toBe('background')->and($p->fuente)->toBe('fused');

    // Reenviar el mismo uuid (otra clave de idempotencia) no lo duplica.
    rcmPuntos($this, $jornada->uuid, [terPunto(0.0001, 1, 10, ['uuid' => $uuid])], 'm2')->assertCreated()
        ->assertJsonPath('data.aceptados', 0)->assertJsonPath('data.duplicados', 1);
});

it('limita el lote a 50 puntos por solicitud', function () {
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    $puntos = array_map(fn (int $i) => terPunto(0.0001, $i / 10), range(1, 51));

    rcmPuntos($this, $jornada->uuid, $puntos, 'grande')->assertUnprocessable()
        ->assertJsonPath('error.codigo', 'rutas.lote_excedido')->assertJsonPath('error.detalles.maximo', 50);
});

it('mantiene la última posición: un respaldo offline más viejo nunca la reemplaza', function () {
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(20));

    rcmPuntos($this, $jornada->uuid, [terPunto(0.0001, 10), terPunto(0.0002, 15, 6, ['bateria' => 70])], 'u1')->assertCreated();
    $ultima = DB::table('ultimas_posiciones_rastreo')->where('usuario_id', $this->gestor->id)->sole();
    expect(CarbonImmutable::parse($ultima->capturado_en)->equalTo(CarbonImmutable::parse(TER_AHORA)->addMinutes(15)))->toBeTrue()
        ->and((int) $ultima->bateria)->toBe(70);

    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(25));
    rcmPuntos($this, $jornada->uuid, [terPunto(0.0003, 5, 10, ['offline' => true])], 'u2')->assertCreated()->assertJsonPath('data.aceptados', 1);
    $despues = DB::table('ultimas_posiciones_rastreo')->where('usuario_id', $this->gestor->id)->sole();

    expect($despues->capturado_en)->toBe($ultima->capturado_en)
        ->and(CarbonImmutable::parse($despues->ultima_comunicacion_en)->equalTo(CarbonImmutable::now()))->toBeTrue();
});

it('difunde la posición en vivo después del commit, a lo más una vez por gestor cada 10 s, en el canal de su sucursal', function () {
    Event::fake([UbicacionGestorActualizada::class]);
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(5));

    rcmPuntos($this, $jornada->uuid, [terPunto(0.0001, 1)], 'd1')->assertCreated();
    rcmPuntos($this, $jornada->uuid, [terPunto(0.0001, 2)], 'd2')->assertCreated();

    Event::assertDispatchedTimes(UbicacionGestorActualizada::class, 1);
    Event::assertDispatched(UbicacionGestorActualizada::class, function (UbicacionGestorActualizada $e) use ($jornada) {
        $canal = $e->broadcastOn()[0]->name;

        return $canal === 'private-empresas.'.$this->empresa->uuid.'.sucursales.'.$this->sucursal->uuid.'.rastreo'
            && $e->broadcastAs() === 'rutas.ubicacion_actualizada'
            && $e->broadcastWith()['jornada_uuid'] === $jornada->uuid
            && $e->broadcastWith()['gestor']['uuid'] === $this->gestor->uuid
            && $e->broadcastWith()['frescura'] === 'antigua'
            && ! array_key_exists('id', $e->broadcastWith());
    });
});

it('autoriza el canal privado solo a quien ve ubicaciones de esa sucursal', function () {
    $supervisor = usuarioConPermisos($this->empresa, terPermisosSupervisor(), $this->sucursal);
    $canal = app(CanalRastreoSucursal::class);

    expect($canal->join($supervisor, $this->empresa->uuid, $this->sucursal->uuid))->toBeTrue()
        ->and($canal->join($this->gestor, $this->empresa->uuid, $this->sucursal->uuid))->toBeFalse()
        ->and($canal->join($supervisor, (string) Str::uuid7(), $this->sucursal->uuid))->toBeFalse()
        ->and($canal->join($supervisor, $this->empresa->uuid, (string) Str::uuid7()))->toBeFalse();
});

it('usa la ventana de jornada de la empresa (cruza la medianoche) cuando la ruta no tiene horarios', function () {
    DB::table('horarios_operacion')->delete();
    DB::table('empresas')->where('id', $this->empresa->id)->update(['zona_horaria' => 'America/Mexico_City']);
    $config = app(ServicioConfiguracion::class);
    $config->establecer($this->empresa->id, 'rutas.rastreo.ventana_inicio', TipoConfiguracion::Texto, '22:00');
    $config->establecer($this->empresa->id, 'rutas.rastreo.ventana_fin', TipoConfiguracion::Texto, '06:00');
    $horario = app(ServicioHorarioRastreo::class);

    expect($horario->permitido($this->ruta, CarbonImmutable::parse('2026-12-11 05:00', 'UTC')))->toBeTrue()  // 23:00 local
        ->and($horario->permitido($this->ruta, CarbonImmutable::parse('2026-12-11 11:59', 'UTC')))->toBeTrue() // 05:59 local
        ->and($horario->permitido($this->ruta, CarbonImmutable::parse('2026-12-11 12:00', 'UTC')))->toBeFalse() // 06:00 local
        ->and($horario->permitido($this->ruta, CarbonImmutable::parse(TER_AHORA, 'UTC')))->toBeFalse();       // 10:00 local

    $resumen = $horario->resumen($this->ruta, CarbonImmutable::parse(TER_AHORA, 'UTC'));
    expect($resumen)->toBe([
        'fuente' => 'empresa', 'activa_ahora' => false, 'zona' => 'America/Mexico_City',
        'proximo_inicio_en' => '2026-12-10T22:00:00-06:00', 'proximo_fin_en' => '2026-12-11T06:00:00-06:00',
    ]);
});

it('publica avisos versionados, exige la versión vigente y registra la aceptación por usuario', function () {
    // Sin aviso publicado: texto del sistema, no exigible.
    $this->getJson('/api/v1/rutas/rastreo/aviso')->assertOk()
        ->assertJsonPath('data.version', ServicioAvisoRastreo::VERSION_SISTEMA)
        ->assertJsonPath('data.exigible', false)->assertJsonPath('data.aceptado', false);

    // Publicar requiere su permiso.
    $cuerpo = ['version' => '2026-12', 'titulo' => 'Aviso de ubicación de trabajo', 'texto' => str_repeat('Tu ubicación se comparte solo en jornada. ', 3)];
    $this->postJson('/api/v1/rutas/rastreo/avisos', $cuerpo)->assertForbidden();
    $admin = usuarioConPermisos($this->empresa, [P::AVISO_RASTREO_PUBLICAR], $this->sucursal);
    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/rutas/rastreo/avisos', $cuerpo)->assertCreated()->assertJsonPath('data.version', '2026-12');
    $this->postJson('/api/v1/rutas/rastreo/avisos', $cuerpo)->assertStatus(409)->assertJsonPath('error.codigo', 'rutas.aviso_version_existente');

    // El gestor debe aceptar la versión vigente.
    $this->actingAs($this->gestor, 'sanctum');
    expect(fn () => app(ServicioJornadas::class)->iniciar($this->gestor, $this->ruta, ['aviso_privacidad_version' => 'v1'], null))
        ->toThrow(ErrorRutas::class, 'Debe aceptar la versión vigente del aviso de privacidad.');
    $this->postJson('/api/v1/rutas/rastreo/aviso/aceptar', ['version' => 'v1', 'acepta' => true])->assertUnprocessable()
        ->assertJsonPath('error.codigo', 'rutas.aviso_desactualizado');
    $this->postJson('/api/v1/rutas/rastreo/aviso/aceptar', ['version' => '2026-12', 'acepta' => false])->assertUnprocessable();
    $this->postJson('/api/v1/rutas/rastreo/aviso/aceptar', ['version' => '2026-12', 'acepta' => true])->assertOk()
        ->assertJsonPath('data.aceptado', true)->assertJsonPath('data.origen', 'publicado');
    $this->postJson('/api/v1/rutas/rastreo/aviso/aceptar', ['version' => '2026-12', 'acepta' => true])->assertOk();

    $jornada = app(ServicioJornadas::class)->iniciar($this->gestor, $this->ruta, ['aviso_privacidad_version' => '2026-12'], null);
    $aceptacion = DB::table('aceptaciones_aviso_rastreo')->where('usuario_id', $this->gestor->id)->sole();
    expect($jornada->aviso_privacidad_version)->toBe('2026-12')
        ->and($aceptacion->origen)->toBe('app')
        ->and($aceptacion->huella_texto)->toBe(hash('sha256', trim($cuerpo['texto'])))
        ->and(fn () => DB::transaction(fn () => DB::table('aceptaciones_aviso_rastreo')->update(['version' => 'x'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('avisos_rastreo')->update(['texto' => 'otro'])))->toThrow(QueryException::class);
});

it('el estado de rastreo da a la app jornada, ventana, cadencia, aviso y frescura de la última posición', function () {
    $this->getJson('/api/v1/rutas/rastreo/estado')->assertOk()
        ->assertJsonPath('data.rastreo_activo', false)->assertJsonPath('data.jornada', null)
        ->assertJsonPath('data.intervalo_sugerido_s.foreground', 15)->assertJsonPath('data.ultima_posicion', null);

    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(2));
    rcmPuntos($this, $jornada->uuid, [terPunto(0.0001, 1)], 'e1')->assertCreated();

    $this->getJson('/api/v1/rutas/rastreo/estado')->assertOk()
        ->assertJsonPath('data.rastreo_activo', true)->assertJsonPath('data.jornada.uuid', $jornada->uuid)
        ->assertJsonPath('data.ventana.activa_ahora', true)->assertJsonPath('data.aviso.aceptado', true)
        ->assertJsonPath('data.ultima_posicion.frescura', 'reciente');

    // En vivo (supervisor): frescura reciente ≤ 2 min, antigua ≤ 15 min, luego sin posición reciente.
    $supervisor = usuarioConPermisos($this->empresa, terPermisosSupervisor(), $this->sucursal);
    $this->actingAs($supervisor, 'sanctum');
    $this->getJson('/api/v1/rutas/jornadas/en-vivo')->assertOk()->assertJsonPath('data.0.frescura', 'reciente')
        ->assertJsonPath('data.0.estado_app', 'foreground');
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(10));
    $this->getJson('/api/v1/rutas/jornadas/en-vivo')->assertOk()->assertJsonPath('data.0.frescura', 'antigua');
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(30));
    $this->getJson('/api/v1/rutas/jornadas/en-vivo')->assertOk()->assertJsonPath('data.0.frescura', 'sin_posicion_reciente');
});
