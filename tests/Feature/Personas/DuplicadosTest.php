<?php

use App\Dominios\Personas\Servicios\BuscadorDuplicados;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(fn () => personasEnEmpresa());

it('detecta duplicado exacto por CURP', function () {
    $p = registrarFisica(['curp' => 'PELJ900101HDFRPN09']);

    $r = app(BuscadorDuplicados::class)->buscar(null, null, 'PELJ900101HDFRPN09');

    expect($r)->toHaveCount(1)->and($r[0]['uuid'])->toBe($p->uuid)->and($r[0]['motivo'])->toBe('curp_identico');
});

it('detecta duplicado probable por nombre similar (acentos/typos) y misma fecha de nacimiento', function () {
    $p = registrarFisica(['nombres' => 'José Luis', 'primer_apellido' => 'Hernández', 'segundo_apellido' => 'Martínez', 'fecha_nacimiento' => '1985-05-20']);
    registrarFisica(['nombres' => 'José Luis', 'primer_apellido' => 'Hernández', 'segundo_apellido' => 'Martínez', 'fecha_nacimiento' => '1985-05-21']);
    registrarFisica(['nombres' => 'Ana', 'primer_apellido' => 'Gómez', 'fecha_nacimiento' => '1985-05-20']);

    $r = app(BuscadorDuplicados::class)->buscar('Jose Luis Hernandes Martinez', '1985-05-20');

    expect($r)->toHaveCount(1)
        ->and($r[0]['uuid'])->toBe($p->uuid)
        ->and($r[0]['motivo'])->toBe('nombre_y_fecha_nacimiento')
        ->and((float) $r[0]['similitud'])->toBeGreaterThan(0.55);
});

it('no encuentra duplicados de otra empresa', function () {
    registrarFisica(['curp' => 'PELJ900101HDFRPN09']);
    personasEnEmpresa();

    expect(app(BuscadorDuplicados::class)->buscar('Juan Pérez López', '1990-01-01', 'PELJ900101HDFRPN09'))->toBe([]);
});
