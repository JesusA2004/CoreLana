<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Contratos\FuenteIngresosCobranzaLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\LayoutsLendus;
use App\Dominios\Reportes\Permisos;

/** «REPORTE DE INGRESOS DEL PERIODO» compatible Lendus (35 columnas + extras). Filas: FuenteIngresosCobranzaLendus (Pagos). */
final class IngresosCobranzaLendus extends DefinicionLendusBase
{
    public function clave(): string
    {
        return 'ingresos_cobranza_lendus';
    }

    public function nombre(): string
    {
        return 'Ingresos cobranza (compatible Lendus)';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_INGRESOS_LENDUS;
    }

    public function reglas(): array
    {
        return RangoReporte::reglas() + ['corte' => ['nullable', 'uuid']];
    }

    public function columnas(): array
    {
        return LayoutsLendus::ingresos();
    }

    public function nombreHoja(): string
    {
        return LayoutsLendus::HOJA_INGRESOS;
    }

    public function filasTitulo(ContextoReporte $contexto): array
    {
        [$desde, $hasta] = RangoReporte::resolver($contexto);

        return [
            [$this->razonSocial($contexto)],
            [$this->lineaSucursales($contexto)],
            ['REPORTE DE INGRESOS DEL PERIODO: DEL '.$desde->toDateString().' AL '.$hasta->toDateString()],
        ];
    }

    public function contar(ContextoReporte $contexto): ?int
    {
        return $this->fuente()->contar($contexto);
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        return $this->fuente()->filas($contexto);
    }

    private function fuente(): FuenteIngresosCobranzaLendus
    {
        return app(FuenteIngresosCobranzaLendus::class);
    }
}
