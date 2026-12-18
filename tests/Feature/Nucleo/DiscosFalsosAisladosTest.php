<?php

use Illuminate\Support\Facades\Storage;

/*
 * tests/TestCase.php: la raíz de Storage::fake() es única por base de pruebas y proceso, para que dos
 * corridas simultáneas (corelana_tN distintas) no se vacíen los discos entre sí.
 */
it('la raíz de los discos falsos incluye la base de pruebas y el pid del proceso', function () {
    $disco = Storage::fake('local');
    $base = (string) config('database.connections.'.config('database.default').'.database');
    $raiz = str_replace('\\', '/', $disco->path(''));

    expect($raiz)->toContain('framework/testing/disks/local_test_'.preg_replace('/[^A-Za-z0-9_]/', '_', $base).'_'.getmypid());

    $disco->put('prueba.txt', 'x');
    expect(is_file($disco->path('prueba.txt')))->toBeTrue();
});
