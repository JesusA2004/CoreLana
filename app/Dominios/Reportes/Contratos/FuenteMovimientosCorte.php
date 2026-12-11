<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Contratos;

use App\Dominios\Reportes\Enums\TipoCorte;
use Carbon\CarbonImmutable;

/**
 * Fuente de movimientos que se reportan por corte (ADR 0005). La implementa cada dominio dueño de una
 * tabla de movimientos con `registrado_en` + `corte_id` (Créditos, Pagos, Caja, Gastos…) y la registra
 * con la etiqueta ETIQUETA:  $this->app->tag([MiFuente::class], FuenteMovimientosCorte::ETIQUETA);
 *
 * Contrato de asignarCorte():
 *  - Un solo UPDATE por lote:  UPDATE <tabla> SET corte_id = :corte WHERE empresa_id = :empresa
 *    AND corte_id IS NULL AND registrado_en <= :instante  (por lotes de ids, cada lote en su transacción).
 *  - Nunca toca filas con corte_id ya asignado (un movimiento tardío, registrado después del cierre,
 *    queda NULL y lo toma el SIGUIENTE corte).
 *  - Idempotente y reanudable (el cierre puede reintentarse con el mismo instante).
 *  - Las tablas inmutables deben permitir SOLO la asignación de corte_id (trigger
 *    corelana_prohibir_modificacion_salvo_corte, docs/cortes.md §3).
 * La base FuenteMovimientosCorteTabla implementa todo esto: basta con indicar la tabla y el tipo.
 */
interface FuenteMovimientosCorte
{
    public const ETIQUETA = 'reportes.fuentes_movimientos_corte';

    /** Identificador estable (p. ej. 'creditos.movimientos_credito'). */
    public function clave(): string;

    /** Tipo de corte al que se asignan estos movimientos. */
    public function tipoCorte(): TipoCorte;

    /** Asigna el corte a los movimientos sin corte registrados hasta el instante; devuelve cuántos asignó. */
    public function asignarCorte(int $empresaId, int $corteId, CarbonImmutable $hastaInstante): int;
}
