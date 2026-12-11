<?php

use App\Dominios\Rutas\Enums\EstadoCobertura;
use App\Dominios\Rutas\Enums\EstadoJornada;
use App\Dominios\Rutas\Enums\EstadoPlanRotacion;
use App\Dominios\Rutas\Enums\EstadoVisita;
use App\Dominios\Rutas\Enums\MotivoCobertura;
use App\Dominios\Rutas\Servicios\EvaluadorRastreo;
use App\Dominios\Rutas\Servicios\ServicioRastreo;
use Carbon\CarbonImmutable;

it('haversine: 0.1° de longitud en el ecuador ≈ 11 119.5 m (esfera R = 6 371 008.8 m)', function () {
    // 2πR/3600 = 6 371 008.8 · 0.00174533 = 11 119.51 m (calculado a mano).
    expect(EvaluadorRastreo::haversine(0.0, -78.5, 0.0, -78.4))->toEqualWithDelta(11119.51, 0.05)
        ->and(EvaluadorRastreo::haversine(10.0, 20.0, 10.0, 20.0))->toBe(0.0);
});

it('la huella de deduplicación es determinista y sensible a coordenada y tiempo', function () {
    $t = CarbonImmutable::parse('2026-12-10 16:00:00.123456', 'UTC');
    $h = ServicioRastreo::huella(19.4326077, -99.1332080, $t);

    expect($h)->toBe(ServicioRastreo::huella(19.4326077, -99.1332080, $t))
        ->and($h)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/')
        ->and($h)->not->toBe(ServicioRastreo::huella(19.4326078, -99.1332080, $t))
        ->and($h)->not->toBe(ServicioRastreo::huella(19.4326077, -99.1332080, $t->addMicrosecond()));
});

it('máquinas de estado de jornada, visita, cobertura y plan de rotación', function () {
    expect(EstadoJornada::Abierta->puedeTransitarA(EstadoJornada::Cerrada))->toBeTrue()
        ->and(EstadoJornada::Cerrada->puedeTransitarA(EstadoJornada::Abierta))->toBeFalse()
        ->and(EstadoVisita::Planeada->puedeTransitarA(EstadoVisita::Realizada))->toBeTrue()
        ->and(EstadoVisita::Realizada->puedeTransitarA(EstadoVisita::NoRealizada))->toBeFalse()
        ->and(EstadoCobertura::Programada->puedeTransitarA(EstadoCobertura::Activa))->toBeTrue()
        ->and(EstadoCobertura::Finalizada->puedeTransitarA(EstadoCobertura::Activa))->toBeFalse()
        ->and(EstadoPlanRotacion::Borrador->puedeTransitarA(EstadoPlanRotacion::Ejecutando))->toBeFalse()
        ->and(EstadoPlanRotacion::Validado->puedeTransitarA(EstadoPlanRotacion::Ejecutando))->toBeTrue()
        ->and(EstadoPlanRotacion::Ejecutado->puedeTransitarA(EstadoPlanRotacion::Cancelado))->toBeFalse()
        ->and(EstadoPlanRotacion::Ejecutando->puedeTransitarA(EstadoPlanRotacion::Fallido))->toBeTrue();
});

it('solo los motivos de ausencia suspenden al gestor fijo', function () {
    expect(array_map(fn (MotivoCobertura $m) => $m->implicaAusencia(), MotivoCobertura::cases()))
        ->toBe([true, true, true, true, false, false]);
});
