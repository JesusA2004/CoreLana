<?php

use Illuminate\Support\Facades\DB;

/*
 * docs/rendimiento.md: fillfactor y autovacuum por tabla, aplicados en la migración del dominio dueño.
 */
it('aplica fillfactor y autovacuum por tabla según docs/rendimiento.md', function () {
    // pg_options_to_table convierte reloptions (text[]) en pares nombre/valor.
    $opciones = fn (string $tabla) => collect(DB::select('SELECT option_name, option_value FROM pg_class c, pg_options_to_table(c.reloptions) WHERE c.oid = ?::regclass', [$tabla]))
        ->pluck('option_value', 'option_name')->all();

    expect($opciones('saldos_credito'))->toMatchArray(['fillfactor' => '80', 'autovacuum_vacuum_scale_factor' => '0.02', 'autovacuum_analyze_scale_factor' => '0.02'])
        ->and($opciones('saldos_credito_conceptos'))->toMatchArray(['fillfactor' => '85'])
        ->and($opciones('cuotas'))->toMatchArray(['fillfactor' => '85'])
        ->and($opciones('sesiones_caja'))->toMatchArray(['fillfactor' => '85', 'autovacuum_vacuum_scale_factor' => '0.05'])
        ->and($opciones('cajas'))->toMatchArray(['fillfactor' => '90'])
        ->and($opciones('secuencias_folios'))->toMatchArray(['fillfactor' => '70', 'autovacuum_vacuum_scale_factor' => '0.0', 'autovacuum_vacuum_threshold' => '1000'])
        ->and($opciones('eventos_outbox'))->toMatchArray(['fillfactor' => '90', 'autovacuum_vacuum_scale_factor' => '0.02'])
        ->and($opciones('claves_idempotencia'))->toMatchArray(['autovacuum_vacuum_scale_factor' => '0.01', 'autovacuum_vacuum_threshold' => '1000'])
        ->and($opciones('jornadas_campo'))->toMatchArray(['fillfactor' => '85']);

    foreach (['movimientos_credito', 'movimientos_caja', 'partidas_contables'] as $soloInsercion) {
        expect($opciones($soloInsercion))->toMatchArray(['autovacuum_vacuum_insert_scale_factor' => '0.05']);
    }
});
