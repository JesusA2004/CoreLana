<?php

namespace App\Nucleo\Outbox;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Relevo del outbox: toma lotes pendientes con FOR UPDATE SKIP LOCKED (seguro con
 * varios relevos en paralelo en distintos servidores) y los encola.
 *
 * Si encolar falla, el evento queda pendiente con backoff; si encolar funciona pero
 * el commit de "publicado" falla, el evento se re-encola: por eso los consumidores
 * son idempotentes por uuid.
 */
final class RelevoOutbox
{
    public function publicarLote(int $limite = 200): int
    {
        return DB::transaction(function () use ($limite) {
            $filas = DB::select(
                'SELECT id, uuid, empresa_id, tipo, agregado_tipo, agregado_id, carga, id_correlacion
                   FROM eventos_outbox
                  WHERE publicado_en IS NULL
                    AND (reintentar_despues_de IS NULL OR reintentar_despues_de <= now())
                  ORDER BY id
                  LIMIT ?
                  FOR UPDATE SKIP LOCKED',
                [$limite]
            );

            $publicados = 0;
            foreach ($filas as $fila) {
                try {
                    /** @var array<string, mixed> $carga */
                    $carga = json_decode((string) $fila->carga, true, 512, JSON_THROW_ON_ERROR);

                    PublicarEventoOutbox::dispatch(new EventoOutbox(
                        uuid: $fila->uuid,
                        empresaId: $fila->empresa_id !== null ? (int) $fila->empresa_id : null,
                        tipo: $fila->tipo,
                        agregadoTipo: $fila->agregado_tipo,
                        agregadoId: (int) $fila->agregado_id,
                        carga: $carga,
                        idCorrelacion: $fila->id_correlacion,
                    ));

                    DB::update('UPDATE eventos_outbox SET publicado_en = now(), intentos = intentos + 1, ultimo_error = NULL WHERE id = ?', [$fila->id]);
                    $publicados++;
                } catch (Throwable $e) {
                    DB::update(
                        "UPDATE eventos_outbox
                            SET intentos = intentos + 1,
                                ultimo_error = ?,
                                reintentar_despues_de = now() + (LEAST(intentos + 1, 10) * interval '30 seconds')
                          WHERE id = ?",
                        [mb_substr($e->getMessage(), 0, 2000), $fila->id]
                    );
                }
            }

            return $publicados;
        });
    }
}
