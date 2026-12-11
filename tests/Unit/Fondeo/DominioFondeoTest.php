<?php

use App\Dominios\Fondeo\Acciones\InstalarReglasFondeo;
use App\Dominios\Fondeo\Datos\ContextoElegibilidad;
use App\Dominios\Fondeo\Enums\EstadoFuenteFondeo;
use App\Dominios\Fondeo\Enums\EstadoLineaFondeo;
use App\Dominios\Fondeo\Enums\TipoFuenteFondeo;
use App\Dominios\Fondeo\Permisos;

it('las máquinas de estado de fuente y línea tienen estados terminales', function () {
    expect(EstadoFuenteFondeo::Activa->puedeCambiarA(EstadoFuenteFondeo::Suspendida))->toBeTrue()
        ->and(EstadoFuenteFondeo::Suspendida->puedeCambiarA(EstadoFuenteFondeo::Activa))->toBeTrue()
        ->and(EstadoFuenteFondeo::Cerrada->transicionesPermitidas())->toBe([])
        ->and(EstadoLineaFondeo::Cancelada->puedeCambiarA(EstadoLineaFondeo::Activa))->toBeFalse();
});

it('solo el capital propio no genera pasivo', function () {
    $conPasivo = array_values(array_filter(TipoFuenteFondeo::cases(), fn ($t) => ! $t->generaPasivo()));
    expect($conPasivo)->toBe([TipoFuenteFondeo::CapitalPropio]);
});

it('el contexto de elegibilidad rechaza float y montos no positivos', function () {
    expect(fn () => new ContextoElegibilidad(1, 1, 1500.5))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ContextoElegibilidad(1, 1, '0.00'))->toThrow(InvalidArgumentException::class)
        ->and((string) (new ContextoElegibilidad(null, null, '1500.5'))->monto)->toBe('1500.50');
});

it('el catálogo de permisos cubre cada acción con nombre <dominio>.<recurso>.<accion>', function () {
    $definiciones = Permisos::definiciones();
    $constantes = (new ReflectionClass(Permisos::class))->getConstants();

    expect(array_values($constantes))->toEqualCanonicalizing(array_keys($definiciones));
    foreach (array_keys($definiciones) as $nombre) {
        expect($nombre)->toMatch('/^fondeo\.[a-z_]+\.[a-z_]+$/');
    }
    expect($definiciones[Permisos::DISPOSICION_REGISTRAR]['por_monto'])->toBeTrue()
        ->and($definiciones[Permisos::PAGO_REGISTRAR]['por_monto'])->toBeTrue();
});

it('las reglas contables de fondeo cubren los tres eventos y cuadran por construcción (cargo y abono por concepto)', function () {
    expect(array_keys(InstalarReglasFondeo::REGLAS))->toBe(['fondeo.disposicion', 'fondeo.pago_pasivo', 'fondeo.interes_pasivo_devengado']);
    foreach (InstalarReglasFondeo::REGLAS as [, , $lineas]) {
        foreach ($lineas as [$cargo, $abono]) {
            expect($cargo)->not->toBe($abono);
        }
    }
});
