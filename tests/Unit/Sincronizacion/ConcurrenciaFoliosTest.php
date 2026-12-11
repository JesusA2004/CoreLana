<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
| Concurrencia REAL (varios procesos PHP, conexiones distintas a PostgreSQL) de la reserva de rangos de folios:
| todos los rangos deben ser disjuntos y cubrir exactamente 1..N sin huecos ni repetidos.
| Sin RefreshDatabase (los procesos hijos deben ver datos confirmados): la prueba crea y limpia su empresa.
*/

uses(TestCase::class);

it('reservas concurrentes desde varios procesos obtienen rangos disjuntos y consecutivos', function () {
    $empresaId = DB::table('empresas')->insertGetId([
        'uuid' => (string) Str::uuid7(), 'clave' => 'CONC'.Str::upper(Str::random(6)), 'razon_social' => 'Concurrencia SA',
        'nombre_comercial' => 'Concurrencia', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $ambito = 'disp:'.Str::uuid7();
    $procesos = 4;
    $veces = 10;
    $cantidad = 7;

    try {
        $env = array_merge(getenv(), ['DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'APP_ENV' => 'testing']);
        $hijos = [];
        for ($p = 0; $p < $procesos; $p++) {
            $hijos[] = proc_open([PHP_BINARY, __DIR__.'/Soporte/reservar_folios.php', (string) $empresaId, $ambito, (string) $veces, (string) $cantidad],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias, base_path(), $env);
            $salidas[$p] = $tuberias;
        }

        $rangos = [];
        foreach ($hijos as $p => $proc) {
            $out = stream_get_contents($salidas[$p][1]);
            $err = stream_get_contents($salidas[$p][2]);
            expect(proc_close($proc))->toBe(0, $err);
            foreach (array_filter(explode("\n", trim((string) $out))) as $linea) {
                [$d, $h] = array_map('intval', explode('-', $linea));
                $rangos[] = [$d, $h];
            }
        }

        expect($rangos)->toHaveCount($procesos * $veces);
        usort($rangos, fn ($a, $b) => $a[0] <=> $b[0]);
        $esperado = 1;
        foreach ($rangos as [$d, $h]) {
            expect($d)->toBe($esperado)->and($h - $d + 1)->toBe($cantidad);
            $esperado = $h + 1;
        }
        // 4 procesos × 10 reservas × 7 = 280 números, sin huecos ni traslapes.
        expect($esperado - 1)->toBe(280)
            ->and((int) DB::table('secuencias_folios')->where('empresa_id', $empresaId)->where('ambito', $ambito)->value('ultimo_valor'))->toBe(280);
    } finally {
        DB::table('secuencias_folios')->where('empresa_id', $empresaId)->delete();
        DB::table('empresas')->where('id', $empresaId)->delete();
    }
});
