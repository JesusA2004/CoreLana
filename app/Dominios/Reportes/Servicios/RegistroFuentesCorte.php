<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Contratos\FuenteMovimientosCorte;
use App\Dominios\Reportes\Contratos\ProveedorSnapshotCorte;
use App\Dominios\Reportes\Enums\TipoCorte;

/** Fuentes de movimientos y proveedores de snapshot registrados por los dominios (etiquetas). */
final class RegistroFuentesCorte
{
    /**
     * @return list<FuenteMovimientosCorte>
     */
    public function fuentes(TipoCorte $tipo): array
    {
        $r = [];
        /** @var iterable<FuenteMovimientosCorte> $fuentes */
        $fuentes = app()->tagged(FuenteMovimientosCorte::ETIQUETA);
        foreach ($fuentes as $fuente) {
            if ($fuente->tipoCorte() === $tipo) {
                $r[] = $fuente;
            }
        }

        return $r;
    }

    /**
     * @return list<ProveedorSnapshotCorte>
     */
    public function proveedores(TipoCorte $tipo): array
    {
        $r = [];
        /** @var iterable<ProveedorSnapshotCorte> $proveedores */
        $proveedores = app()->tagged(ProveedorSnapshotCorte::ETIQUETA);
        foreach ($proveedores as $proveedor) {
            if (in_array($tipo, $proveedor->tiposCorte(), true)) {
                $r[] = $proveedor;
            }
        }

        return $r;
    }
}
