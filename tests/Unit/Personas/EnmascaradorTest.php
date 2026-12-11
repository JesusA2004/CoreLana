<?php

use App\Dominios\Personas\Servicios\Enmascarador;
use App\Dominios\Personas\Servicios\HasherPii;

it('enmascara CURP dejando los dos últimos caracteres', function () {
    expect(Enmascarador::curp('PELJ900101HDFRPN09'))->toBe('****************09');
});

it('enmascara teléfono, RFC y correo', function () {
    expect(Enmascarador::telefono('5512345678'))->toBe('******5678')
        ->and(Enmascarador::rfc('PELJ900101AB1'))->toBe('**********AB1')
        ->and(Enmascarador::correo('juan.perez@x.com'))->toBe('j*********@x.com')
        ->and(Enmascarador::curp(null))->toBeNull();
});

it('normaliza valores y nombres para hash y búsqueda', function () {
    expect(HasherPii::normalizar(' pelj-900101 hdf ñ '))->toBe('PELJ900101HDFN')
        ->and(HasherPii::nombreBusqueda('  José   ÁLVAREZ  Núñez '))->toBe('jose alvarez nunez');
});
