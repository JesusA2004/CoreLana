<?php

use App\Nucleo\Auditoria\ArchivadorAuditoria;
use App\Nucleo\Auditoria\ParticionesAuditoria;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    config()->set('retencion.auditoria.disco', 'local');

    // Partición de enero de 2020 (fuera de 24 meses en línea) con 3 filas.
    app(ParticionesAuditoria::class)->crear(0, CarbonImmutable::parse('2020-01-10'), CarbonImmutable::parse('2020-01-01'));
    foreach (['2020-01-05', '2020-01-15', '2020-01-25'] as $i => $dia) {
        DB::insert(
            'INSERT INTO bitacoras_auditoria (creado_en, accion, valores_despues) VALUES (?::timestamptz, ?, ?::jsonb)',
            [$dia.' 10:00:00+00', 'prueba.archivo.'.$i, json_encode(['n' => $i, 'texto' => 'año ñ'])]
        );
    }
});

it('la simulación solo informa: no escribe archivo ni separa la partición', function () {
    $r = app(ArchivadorAuditoria::class)->ejecutar(false);

    expect($r)->toHaveCount(1)
        ->and($r[0]['particion'])->toBe('bitacoras_auditoria_2020_01')
        ->and($r[0]['filas'])->toBe(3)
        ->and(Storage::disk('local')->exists('plataforma/archivo/auditoria/2020-01.ndjson.gz'))->toBeFalse()
        ->and(app(ParticionesAuditoria::class)->existe('bitacoras_auditoria_2020_01'))->toBeTrue()
        ->and(DB::table('registros_retencion')->where('accion', 'archivo_particion')->value('modo'))->toBe('simulacion');
});

it('exporta, verifica con hash y solo entonces separa y elimina la partición', function () {
    $this->artisan('corelana:auditoria:archivar', ['--ejecutar' => true])->assertSuccessful();

    $disco = Storage::disk('local');
    $archivo = 'plataforma/archivo/auditoria/2020-01.ndjson.gz';
    $manifiesto = json_decode($disco->get('plataforma/archivo/auditoria/2020-01.manifest.json'), true);
    $contenido = gzdecode($disco->get($archivo));
    $lineas = array_values(array_filter(explode("\n", $contenido)));

    expect($manifiesto['filas'])->toBe(3)
        ->and($manifiesto['sha256_contenido'])->toBe(hash('sha256', $contenido))
        ->and($manifiesto['sha256_archivo'])->toBe(hash('sha256', $disco->get($archivo)))
        ->and($lineas)->toHaveCount(3)
        ->and(json_decode($lineas[0], true)['accion'])->toBe('prueba.archivo.0')
        ->and(json_decode($lineas[2], true)['valores_despues']['texto'])->toBe('año ñ')
        ->and(app(ParticionesAuditoria::class)->existe('bitacoras_auditoria_2020_01'))->toBeFalse()
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'like', 'prueba.archivo.%')->count())->toBe(0);

    $registro = DB::table('registros_retencion')->where('accion', 'archivo_particion')->where('modo', 'ejecucion')->first();
    expect($registro->resultado)->toBe('exito')
        ->and((int) $registro->filas_archivadas)->toBe(3)
        ->and($registro->archivo)->toBe($archivo)
        ->and($registro->hash_sha256)->toBe($manifiesto['sha256_archivo']);
});

it('la verificación rechaza un archivo alterado', function () {
    $disco = Storage::disk('local');
    $disco->put('x.ndjson.gz', gzencode("{\"a\":1}\n"));
    $disco->put('x.manifest.json', json_encode(['filas' => 1, 'sha256_contenido' => str_repeat('0', 64), 'sha256_archivo' => hash('sha256', $disco->get('x.ndjson.gz'))]));

    expect(fn () => app(ArchivadorAuditoria::class)->verificar($disco, 'x.ndjson.gz', 'x.manifest.json', 1))
        ->toThrow(RuntimeException::class, 'contenido');
});

it('respeta los meses en línea: una partición reciente no se archiva', function () {
    $r = app(ArchivadorAuditoria::class)->ejecutar(true, 24, CarbonImmutable::parse('2021-06-15'));

    expect($r)->toBe([])->and(app(ParticionesAuditoria::class)->existe('bitacoras_auditoria_2020_01'))->toBeTrue();
});
