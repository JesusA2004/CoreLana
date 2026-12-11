<?php

use App\Dominios\Auditoria\Escuchas\AplicarLimitesConexion;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;

/** Conexión aparte (no la de la transacción de la prueba) con límites dados. */
function conexionConLimites(string $nombre, array $limites, bool $pgbouncer = false): Connection
{
    config()->set("database.connections.{$nombre}", array_merge(config('database.connections.pgsql'), [
        'limites' => $limites, 'pgbouncer' => $pgbouncer, 'read' => null, 'write' => null, 'sticky' => false,
        'host' => config('database.connections.pgsql.write.host.0', '127.0.0.1'),
    ]));

    return DB::connection($nombre);
}

afterEach(function () {
    foreach (['limites_a', 'limites_b', 'limites_c'] as $n) {
        DB::purge($n);
    }
});

it('aplica statement_timeout y lock_timeout de la configuración de la conexión', function () {
    $conexion = conexionConLimites('limites_a', ['statement_timeout_ms' => 12345, 'lock_timeout_ms' => 2500, 'idle_in_transaction_ms' => 60000, 'aplicar_en_consola' => true]);

    (new AplicarLimitesConexion)->handle(new ConnectionEstablished($conexion));

    expect($conexion->selectOne('SHOW statement_timeout')->statement_timeout)->toBe('12345ms')
        ->and($conexion->selectOne('SHOW lock_timeout')->lock_timeout)->toBe('2500ms')
        ->and($conexion->selectOne('SHOW idle_in_transaction_session_timeout')->idle_in_transaction_session_timeout)->toBe('1min');
});

it('no aplica límites en consola por omisión ni detrás de PgBouncer', function () {
    $consola = conexionConLimites('limites_b', ['statement_timeout_ms' => 1000, 'aplicar_en_consola' => false]);
    $bouncer = conexionConLimites('limites_c', ['statement_timeout_ms' => 1000, 'aplicar_en_consola' => true], true);

    (new AplicarLimitesConexion)->handle(new ConnectionEstablished($consola));
    (new AplicarLimitesConexion)->handle(new ConnectionEstablished($bouncer));

    expect($consola->selectOne('SHOW statement_timeout')->statement_timeout)->not->toBe('1s')
        ->and($bouncer->selectOne('SHOW statement_timeout')->statement_timeout)->not->toBe('1s');
});
