<?php

declare(strict_types=1);

namespace App\Dominios\Auditoria\Escuchas;

use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\PostgresConnection;

/**
 * Límites por conexión (docs/rendimiento.md): al abrir una conexión PostgreSQL aplica
 * statement_timeout, lock_timeout e idle_in_transaction_session_timeout según
 * config('database.connections.<conexion>.limites'):
 *
 *   pgsql (aplicación): 30 s / 10 s / 60 s — una consulta lenta no retiene un worker web ni candados.
 *   reportes (réplica): 15 min / 10 s  — reportes masivos, nunca contra el primario.
 *
 * Solo en solicitudes HTTP salvo `aplicar_en_consola` (migraciones y comandos de mantenimiento
 * fijan sus propios límites, p. ej. la retención por lotes). Con PgBouncer en modo transacción un
 * SET de sesión se filtraría a otros clientes: ahí se omite y se usa `ALTER ROLE ... SET`.
 *
 * Se publica como escucha auto-descubierta (app/Dominios/* /Escuchas) del módulo de plataforma.
 */
final class AplicarLimitesConexion
{
    public function handle(ConnectionEstablished $evento): void
    {
        $conexion = $evento->connection;
        if (! $conexion instanceof PostgresConnection) {
            return;
        }

        /** @var array{statement_timeout_ms?: int, lock_timeout_ms?: int, idle_in_transaction_ms?: int, aplicar_en_consola?: bool}|null $limites */
        $limites = $conexion->getConfig('limites');
        if (! is_array($limites) || (bool) $conexion->getConfig('pgbouncer')) {
            return;
        }
        if (app()->runningInConsole() && ! ($limites['aplicar_en_consola'] ?? false)) {
            return;
        }

        $sql = sprintf(
            'SET statement_timeout = %d; SET lock_timeout = %d; SET idle_in_transaction_session_timeout = %d',
            (int) ($limites['statement_timeout_ms'] ?? 0),
            (int) ($limites['lock_timeout_ms'] ?? 0),
            (int) ($limites['idle_in_transaction_ms'] ?? 0),
        );

        $conexion->getPdo()->exec($sql);
        $lectura = $conexion->getReadPdo();
        if ($lectura !== $conexion->getPdo()) {
            $lectura->exec($sql);
        }
    }
}
