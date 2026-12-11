<?php

declare(strict_types=1);

namespace App\Nucleo\Retencion;

use Illuminate\Support\Facades\DB;

/**
 * Impide que una política de retención toque registros financieros o inmutables.
 *
 * Una tabla se rechaza si:
 *  1. no existe o no es una tabla ordinaria (las particionadas usan DETACH/DROP de particiones);
 *  2. ella (o su tabla particionada madre) tiene un trigger que ejecuta corelana_prohibir_modificacion()
 *     o CUALQUIER trigger BEFORE DELETE por fila (los dominios protegen sus agregados con funciones
 *     propias, p. ej. creditos_proteger(); una tabla así nunca es desechable);
 *  3. coincide con un patrón de config('retencion.tablas_prohibidas').
 *
 * El chequeo 2 consulta pg_trigger en cada ejecución: si mañana un dominio vuelve inmutable una
 * tabla, la política deja de ejecutarse sin cambiar código.
 */
final class GuardiaInmutabilidad
{
    /**
     * @throws RetencionRechazada
     */
    public function verificar(string $tabla): void
    {
        $clase = DB::selectOne('SELECT c.relkind AS tipo FROM pg_class c WHERE c.oid = to_regclass(?)', [$tabla]);
        if ($clase === null) {
            throw new RetencionRechazada("La tabla {$tabla} no existe.");
        }
        if ($this->tieneTriggerInmutable($tabla)) {
            throw new RetencionRechazada("La tabla {$tabla} es inmutable o está protegida contra borrado (trigger corelana_prohibir_modificacion o BEFORE DELETE): no admite depuración por filas.");
        }

        if ($clase->tipo !== 'r') {
            // Particionadas (p) se depuran por partición (DETACH/DROP), nunca por filas.
            throw new RetencionRechazada("La tabla {$tabla} no es una tabla ordinaria (relkind {$clase->tipo}): use retención por particiones.");
        }

        foreach ((array) config('retencion.tablas_prohibidas', []) as $patron) {
            $coincide = (bool) DB::selectOne('SELECT ? LIKE ? AS c', [$tabla, (string) $patron])->c;
            if ($coincide) {
                throw new RetencionRechazada("La tabla {$tabla} está en la lista de tablas prohibidas para retención ({$patron}).");
            }
        }
    }

    public function tieneTriggerInmutable(string $tabla): bool
    {
        $fila = DB::selectOne(
            "SELECT EXISTS (
                SELECT 1
                  FROM pg_trigger t
                  JOIN pg_proc p ON p.oid = t.tgfoid
                 WHERE NOT t.tgisinternal
                   AND (p.proname = 'corelana_prohibir_modificacion' OR ((t.tgtype & 1) <> 0 AND (t.tgtype & 2) <> 0 AND (t.tgtype & 8) <> 0))
                   AND (t.tgrelid = to_regclass(?)
                        OR t.tgrelid IN (SELECT i.inhparent FROM pg_inherits i WHERE i.inhrelid = to_regclass(?)))
            ) AS inmutable",
            [$tabla, $tabla]
        );

        return (bool) ($fila->inmutable ?? false);
    }
}
