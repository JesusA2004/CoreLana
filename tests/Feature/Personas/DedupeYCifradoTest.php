<?php

use App\Dominios\Personas\Excepciones\PersonaDuplicada;
use App\Dominios\Personas\Modelos\PersonaFisica;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

it('rechaza el mismo CURP dos veces en la misma empresa, aunque cambie el formato', function () {
    personasEnEmpresa();
    $p = registrarFisica(['curp' => 'PELJ900101HDFRPN09']);

    expect(fn () => registrarFisica(['curp' => ' pelj900101hdfrpn09 ']))
        ->toThrow(fn (PersonaDuplicada $e) => expect($e->personaExistenteUuid)->toBe($p->uuid));
});

it('rechaza RFC duplicado en la misma empresa', function () {
    personasEnEmpresa();
    registrarFisica(['rfc' => 'PELJ900101AB1']);

    registrarFisica(['rfc' => 'PELJ900101AB1', 'nombres' => 'Otro']);
})->throws(PersonaDuplicada::class);

it('permite el mismo CURP en otra empresa y el hash difiere por empresa', function () {
    personasEnEmpresa();
    registrarFisica(['curp' => 'PELJ900101HDFRPN09']);
    $hashA = DB::table('personas_fisicas')->value('curp_hash');

    personasEnEmpresa();
    registrarFisica(['curp' => 'PELJ900101HDFRPN09']);

    $hashes = DB::table('personas_fisicas')->pluck('curp_hash');
    expect($hashes)->toHaveCount(2)->and($hashes[1])->not->toBe($hashA);
});

it('el índice único de la base de datos impide duplicados aunque se salte la acción', function () {
    personasEnEmpresa();
    $a = registrarFisica(['curp' => 'PELJ900101HDFRPN09']);
    $b = registrarFisica(['nombres' => 'Otra']);

    $fisica = PersonaFisica::where('persona_id', $b->id)->firstOrFail();
    $fisica->curp_cifrado = 'PELJ900101HDFRPN09';

    expect(fn () => $fisica->save())->toThrow(UniqueConstraintViolationException::class);
});

it('guarda CURP y RFC cifrados: la consulta cruda no contiene el texto plano', function () {
    personasEnEmpresa();
    registrarFisica(['curp' => 'PELJ900101HDFRPN09', 'rfc' => 'PELJ900101AB1']);

    $fila = DB::selectOne('SELECT curp_cifrado, rfc_cifrado, curp_hash FROM personas_fisicas');

    expect($fila->curp_cifrado)->not->toContain('PELJ900101HDFRPN09')
        ->and($fila->rfc_cifrado)->not->toContain('PELJ900101AB1')
        ->and(strlen($fila->curp_hash))->toBe(64)
        ->and(PersonaFisica::first()->curp_cifrado)->toBe('PELJ900101HDFRPN09');
});

it('falla cerrado si no hay empresa en contexto', function () {
    app(ContextoEmpresa::class)->limpiar();
    registrarFisica();
})->throws(SinContextoEmpresa::class);
