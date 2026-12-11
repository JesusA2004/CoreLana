<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Contratos\DefinicionReporte;
use App\Dominios\Reportes\Definiciones\BitacoraReportes;
use App\Dominios\Reportes\Definiciones\CarteraCorte;
use App\Dominios\Reportes\Definiciones\ColocacionLendus;
use App\Dominios\Reportes\Definiciones\CostoPorColaborador;
use App\Dominios\Reportes\Definiciones\CostoPorSucursal;
use App\Dominios\Reportes\Definiciones\EmpleadosLendus;
use App\Dominios\Reportes\Definiciones\GastosDetallado;
use App\Dominios\Reportes\Definiciones\GastosLendus;
use App\Dominios\Reportes\Definiciones\GastosPorCaja;
use App\Dominios\Reportes\Definiciones\IngresosCobranzaLendus;
use App\Dominios\Reportes\Definiciones\OpexPorPeriodo;
use App\Dominios\Reportes\Definiciones\SaldosLendus;
use App\Dominios\Reportes\Excepciones\ErrorReportes;

/**
 * Registro de tipos de reporte: los propios del dominio + los etiquetados por otros dominios
 * (DefinicionReporte::ETIQUETA). Una clave etiquetada reemplaza a la propia (p. ej. Pagos puede
 * registrar su propio ingresos_cobranza_lendus).
 */
final class RegistroReportes
{
    /** Definiciones del dominio Reportes. */
    public const PROPIAS = [
        GastosLendus::class, GastosDetallado::class, GastosPorCaja::class, CostoPorColaborador::class, CostoPorSucursal::class,
        OpexPorPeriodo::class, BitacoraReportes::class, CarteraCorte::class,
        // Layouts Lendus cuyas filas entregan otros dominios (proveedores con implementación nula por omisión).
        ColocacionLendus::class, IngresosCobranzaLendus::class, SaldosLendus::class, EmpleadosLendus::class,
    ];

    /** @var array<string, DefinicionReporte>|null */
    private ?array $definiciones = null;

    /**
     * @return array<string, DefinicionReporte>
     */
    public function todas(): array
    {
        if ($this->definiciones === null) {
            $this->definiciones = [];
            foreach (self::PROPIAS as $clase) {
                /** @var DefinicionReporte $definicion */
                $definicion = app($clase);
                $this->definiciones[$definicion->clave()] = $definicion;
            }
            /** @var iterable<DefinicionReporte> $etiquetadas */
            $etiquetadas = app()->tagged(DefinicionReporte::ETIQUETA);
            foreach ($etiquetadas as $definicion) {
                $this->definiciones[$definicion->clave()] = $definicion;
            }
            ksort($this->definiciones);
        }

        return $this->definiciones;
    }

    public function obtener(string $clave): DefinicionReporte
    {
        return $this->todas()[$clave] ?? throw new ErrorReportes('tipo_inexistente', "El tipo de reporte «{$clave}» no existe.", ['tipo' => $clave], 404);
    }
}
