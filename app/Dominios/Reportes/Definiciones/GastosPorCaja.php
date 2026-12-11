<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Permisos;
use Illuminate\Database\Query\Builder;

/** Gastos aplicados por caja (pagos en efectivo desde la caja; los pagados por banco salen como «Banco»). */
final class GastosPorCaja extends CostoGastosBase
{
    public function clave(): string
    {
        return 'gastos_por_caja';
    }

    public function nombre(): string
    {
        return 'Gastos por caja';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_GASTOS_POR_CAJA;
    }

    protected function dimensiones(): array
    {
        return [
            'sucursal' => ['Sucursal', 's.nombre'],
            'caja' => ['Caja', "COALESCE(cj.nombre, 'Banco')"],
            'clasificacion' => ['Clasificación OPEX', 'cl.nombre'],
        ];
    }

    protected function unir(Builder $consulta, ContextoReporte $contexto): Builder
    {
        return $consulta->leftJoin('sesiones_caja as sc', 'sc.id', '=', 'g.sesion_caja_id')->leftJoin('cajas as cj', 'cj.id', '=', 'sc.caja_id');
    }
}
