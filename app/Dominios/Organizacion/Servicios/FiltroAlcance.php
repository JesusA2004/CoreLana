<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Servicios;

use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use Illuminate\Contracts\Database\Query\Builder as ContratoConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Filtra listados al alcance organizacional del usuario (una asignación superior cubre las inferiores).
 */
final class FiltroAlcance
{
    /**
     * Subconsulta con los ids de sucursales cubiertas por el alcance.
     */
    public static function sucursales(AlcanceUsuario $a): ContratoConsulta
    {
        return DB::table('sucursales')->select('id')->where(function ($q) use ($a): void {
            $q->whereIn('region_id', self::ids($a->regiones))
                ->orWhereIn('zona_id', self::ids($a->zonas))
                ->orWhereIn('id', self::ids($a->sucursales));
        });
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $q
     */
    public static function aplicarRegiones(Builder $q, AlcanceUsuario $a): void
    {
        if (! $a->total) {
            $q->whereIn('id', self::ids($a->regiones));
        }
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $q
     */
    public static function aplicarZonas(Builder $q, AlcanceUsuario $a): void
    {
        if (! $a->total) {
            $q->where(fn ($w) => $w->whereIn('region_id', self::ids($a->regiones))->orWhereIn('id', self::ids($a->zonas)));
        }
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $q
     */
    public static function aplicarSucursales(Builder $q, AlcanceUsuario $a): void
    {
        if (! $a->total) {
            $q->whereIn('sucursales.id', self::sucursales($a));
        }
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $q
     */
    public static function aplicarNodos(Builder $q, AlcanceUsuario $a): void
    {
        if (! $a->total) {
            $q->where(fn ($w) => $w->whereIn('sucursal_id', self::sucursales($a))->orWhereIn('id', self::ids($a->nodos)));
        }
    }

    /**
     * Para tablas con sucursal_id / nodo_operativo_id (horarios).
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $q
     */
    public static function aplicarSucursalONodo(Builder $q, AlcanceUsuario $a): void
    {
        if (! $a->total) {
            $nodos = DB::table('nodos_operativos')->select('id')
                ->where(fn ($w) => $w->whereIn('sucursal_id', self::sucursales($a))->orWhereIn('id', self::ids($a->nodos)));

            $q->where(fn ($w) => $w->whereIn('sucursal_id', self::sucursales($a))->orWhereIn('nodo_operativo_id', $nodos));
        }
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return $ids === [] ? [0] : $ids;
    }
}
