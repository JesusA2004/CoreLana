<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Contratos;

use App\Dominios\Reportes\Datos\ResultadoSnapshot;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Modelos\Corte;

/**
 * Proveedor de snapshots de un corte. Créditos implementará el de cartera (una fila por crédito en
 * snapshots_cartera con todas las columnas del Analítico de Saldos, leyendo del PRIMARIO dentro del
 * cierre). Registro:  $this->app->tag([MiProveedor::class], ProveedorSnapshotCorte::ETIQUETA);
 *
 * Contrato de generar():
 *  - Se invoca con el corte en estado `cerrando` (con cerrado_en fijado) y la empresa en contexto.
 *  - Debe ser idempotente: reemplaza sus filas previas de ese corte (EscritorSnapshotCartera::reemplazar
 *    lo hace) porque el cierre es reanudable.
 *  - Calcula la foto «al cierre»: saldos con fecha de negocio = fecha_corte y movimientos con
 *    corte_id <= este corte; nunca lee la réplica.
 *  - Al quedar el corte `cerrado`, sus filas son inmutables (trigger reportes_proteger_corte_cerrado).
 */
interface ProveedorSnapshotCorte
{
    public const ETIQUETA = 'reportes.proveedores_snapshot_corte';

    public function clave(): string;

    /**
     * @return list<TipoCorte>
     */
    public function tiposCorte(): array;

    public function generar(Corte $corte): ResultadoSnapshot;
}
