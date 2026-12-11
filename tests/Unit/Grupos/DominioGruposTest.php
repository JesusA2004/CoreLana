<?php

use App\Dominios\Grupos\Datos\ConteoSexo;
use App\Dominios\Grupos\Enums\CargoIntegrante;
use App\Dominios\Grupos\Enums\EstadoGrupo;
use App\Dominios\Grupos\Permisos;

it('la máquina de estados del grupo solo inicia ciclos desde activo y disuelto es terminal', function () {
    expect(EstadoGrupo::Formacion->puedeCambiarA(EstadoGrupo::Activo))->toBeTrue()
        ->and(EstadoGrupo::Formacion->puedeCambiarA(EstadoGrupo::Suspendido))->toBeFalse()
        ->and(EstadoGrupo::Suspendido->puedeCambiarA(EstadoGrupo::Activo))->toBeTrue()
        ->and(EstadoGrupo::Disuelto->transicionesPermitidas())->toBe([])
        ->and(EstadoGrupo::Suspendido->admiteAltas())->toBeFalse()
        ->and(EstadoGrupo::Activo->admiteAltas())->toBeTrue();
});

it('solo los cargos de mesa directiva son únicos', function () {
    expect(array_map(fn ($c) => $c->value, array_values(array_filter(CargoIntegrante::cases(), fn ($c) => $c->esDirectivo()))))
        ->toBe(['presidenta', 'tesorera', 'secretaria']);
});

it('el conteo por sexo suma su total', function () {
    expect((new ConteoSexo(2, 3, 0, 1))->aArreglo())->toBe(['hombres' => 2, 'mujeres' => 3, 'otros' => 0, 'sin_dato' => 1, 'total' => 6]);
});

it('el catálogo de permisos cubre cada acción con nombre <dominio>.<recurso>.<accion>', function () {
    $definiciones = Permisos::definiciones();
    expect(array_values((new ReflectionClass(Permisos::class))->getConstants()))->toEqualCanonicalizing(array_keys($definiciones));
    foreach (array_keys($definiciones) as $nombre) {
        expect($nombre)->toMatch('/^grupos\.[a-z_]+\.[a-z_]+$/');
    }
});
