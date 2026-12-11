<?php

namespace App\Nucleo\Outbox;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Garantiza que un consumidor procese un evento una sola vez aunque la cola lo entregue
 * varias veces (las colas son "al menos una vez", nunca "exactamente una vez").
 *
 * El registro en eventos_procesados y los efectos del consumidor se confirman en la misma
 * transacción: o pasan ambos o ninguno.
 */
final class ProcesadorIdempotente
{
    /**
     * @param  Closure(): void  $efecto
     * @return bool true si se procesó ahora; false si ya había sido procesado.
     */
    public static function unaVez(string $consumidor, string $eventoUuid, Closure $efecto): bool
    {
        return DB::transaction(function () use ($consumidor, $eventoUuid, $efecto) {
            $insertado = DB::selectOne(
                'INSERT INTO eventos_procesados (consumidor, evento_uuid, procesado_en) VALUES (?, ?, now())
                 ON CONFLICT DO NOTHING RETURNING evento_uuid',
                [$consumidor, $eventoUuid]
            );

            if ($insertado === null) {
                return false;
            }

            $efecto();

            return true;
        });
    }
}
