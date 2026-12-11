<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Contratos\FuenteColocacionLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\LayoutsLendus;
use App\Dominios\Reportes\Permisos;
use Carbon\CarbonImmutable;

/** «REPORTE DE COLOCACIÓN POR PERIODO» compatible Lendus (73 columnas). Filas: FuenteColocacionLendus (Créditos/Desembolsos). */
final class ColocacionLendus extends DefinicionLendusBase
{
    public function clave(): string
    {
        return 'colocacion_lendus';
    }

    public function nombre(): string
    {
        return 'Colocación (compatible Lendus)';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_COLOCACION_LENDUS;
    }

    public function reglas(): array
    {
        return RangoReporte::reglas();
    }

    public function columnas(): array
    {
        return LayoutsLendus::colocacion();
    }

    public function nombreHoja(): string
    {
        return LayoutsLendus::HOJA_COLOCACION;
    }

    public function filasTitulo(ContextoReporte $contexto): array
    {
        [$desde, $hasta] = RangoReporte::resolver($contexto);

        return [
            [$this->lineaSucursales($contexto)],
            ['Promotor: TODOS | Tipo de cliente: TODOS | Fondo: TODOS | Tipo de crédito: TODOS'],
            ['REPORTE DE COLOCACIÓN POR PERIODO DEL: '.$desde->toDateString().' AL '.$hasta->toDateString(), 'Fecha de impresión:', CarbonImmutable::now($contexto->zonaHoraria)->format('d/m/Y')],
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

    private function fuente(): FuenteColocacionLendus
    {
        return app(FuenteColocacionLendus::class);
    }
}
