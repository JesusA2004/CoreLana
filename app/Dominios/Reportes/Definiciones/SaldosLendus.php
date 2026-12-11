<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Contratos\FuenteSaldosLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\LayoutsLendus;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\ResolutorCorte;

/**
 * «ANALÍTICO DE SALDOS DE CLIENTES AL …» compatible Lendus (156 columnas; encabezados en la fila 5).
 * Por omisión se arma desde snapshots_cartera de un corte de cartera cerrado (reproducible).
 */
final class SaldosLendus extends DefinicionLendusBase
{
    public function clave(): string
    {
        return 'saldos_lendus';
    }

    public function nombre(): string
    {
        return 'Analítico de saldos (compatible Lendus)';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_SALDOS_LENDUS;
    }

    public function reglas(): array
    {
        return ['corte' => ['required', 'uuid'], 'sucursales' => ['nullable', 'array', 'max:500'], 'sucursales.*' => ['uuid']];
    }

    public function columnas(): array
    {
        return LayoutsLendus::saldos();
    }

    public function nombreHoja(): string
    {
        return LayoutsLendus::HOJA_SALDOS;
    }

    public function filasTitulo(ContextoReporte $contexto): array
    {
        $corte = ResolutorCorte::cerrado($contexto, (string) $contexto->parametro('corte'));
        $filtros = array_fill(0, 12, null);
        $filtros[0] = 'Promotor: TODOS';
        $filtros[5] = 'Tipo de cliente: TODOS';
        $filtros[10] = 'Fondo: TODOS';
        $filtros[11] = 'Tipo de crédito: TODOS';

        return [
            [$this->razonSocial($contexto)],
            [$this->lineaSucursales($contexto)],
            $filtros,
            ['ANALÍTICO DE SALDOS DE CLIENTES AL '.$corte->fecha_corte],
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

    private function fuente(): FuenteSaldosLendus
    {
        return app(FuenteSaldosLendus::class);
    }
}
