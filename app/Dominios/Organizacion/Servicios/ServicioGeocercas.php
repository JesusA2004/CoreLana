<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Servicios;

use App\Dominios\Organizacion\Modelos\Geocerca;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Consultas geoespaciales con PostGIS sobre geography (SRID 4326, distancias en METROS).
 *
 * - puntoDentro(): ST_Covers si la precisión es 0; con precisión > 0 usa ST_DWithin
 *   (el punto se considera dentro si su círculo de incertidumbre GPS toca la geocerca).
 * - cercanos(): geocercas activas a menos de `radio` metros, ordenadas por distancia.
 */
final class ServicioGeocercas
{
    /** Tolerancia máxima aceptada para evitar que una mala lectura GPS "entre" a todo. */
    public const PRECISION_MAXIMA_METROS = 500.0;

    public function __construct(private readonly ContextoEmpresa $contexto) {}

    public function puntoDentro(Geocerca $geocerca, float $latitud, float $longitud, float $precisionMetros = 0.0): bool
    {
        $this->validar($latitud, $longitud);

        if ($precisionMetros < 0) {
            throw new InvalidArgumentException('La precisión no puede ser negativa.');
        }

        $precision = min($precisionMetros, self::PRECISION_MAXIMA_METROS);

        $sql = $precision > 0
            ? 'SELECT ST_DWithin(geometria, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?) AS dentro FROM geocercas WHERE id = ? AND empresa_id = ?'
            : 'SELECT ST_Covers(geometria, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) AS dentro FROM geocercas WHERE id = ? AND empresa_id = ?';

        $parametros = $precision > 0
            ? [$longitud, $latitud, $precision, $geocerca->id, $geocerca->empresa_id]
            : [$longitud, $latitud, $geocerca->id, $geocerca->empresa_id];

        $fila = DB::selectOne($sql, $parametros);

        return (bool) ($fila->dentro ?? false);
    }

    /**
     * Distancia en metros del punto al borde de la geocerca (0 si está dentro).
     */
    public function distanciaMetros(Geocerca $geocerca, float $latitud, float $longitud): float
    {
        $this->validar($latitud, $longitud);

        $fila = DB::selectOne(
            'SELECT ST_Distance(geometria, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) AS distancia FROM geocercas WHERE id = ? AND empresa_id = ?',
            [$longitud, $latitud, $geocerca->id, $geocerca->empresa_id],
        );

        return (float) ($fila->distancia ?? INF);
    }

    /**
     * Geocercas activas de la empresa en contexto a menos de $radioMetros del punto.
     *
     * @return Collection<int, Geocerca>
     */
    public function cercanos(float $latitud, float $longitud, float $radioMetros): Collection
    {
        $this->validar($latitud, $longitud);

        if ($radioMetros <= 0 || $radioMetros > 200_000) {
            throw new InvalidArgumentException('El radio debe estar entre 0 y 200 km.');
        }

        $punto = 'ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography';

        return Geocerca::query()
            ->select('geocercas.*')
            ->selectRaw("ST_Distance(geometria, {$punto}) AS distancia_metros", [$longitud, $latitud])
            ->where('activa', true)
            ->whereRaw("ST_DWithin(geometria, {$punto}, ?)", [$longitud, $latitud, $radioMetros])
            ->orderBy('distancia_metros')
            ->get();
    }

    /**
     * Sucursales de la empresa en contexto a menos de $radioMetros, por distancia.
     *
     * @return Collection<int, Sucursal>
     */
    public function sucursalesCercanas(float $latitud, float $longitud, float $radioMetros): Collection
    {
        $this->validar($latitud, $longitud);
        $punto = 'ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography';

        return Sucursal::query()
            ->select('sucursales.*')
            ->selectRaw("ST_Distance(ubicacion, {$punto}) AS distancia_metros", [$longitud, $latitud])
            ->whereNotNull('ubicacion')
            ->whereRaw("ST_DWithin(ubicacion, {$punto}, ?)", [$longitud, $latitud, $radioMetros])
            ->orderBy('distancia_metros')
            ->get();
    }

    /**
     * Construye la expresión SQL de la geometría de un círculo (polígono por ST_Buffer).
     *
     * @return array{0: string, 1: list<float>}
     */
    public static function expresionCirculo(float $latitud, float $longitud, float $radioMetros): array
    {
        return [
            'ST_Multi(ST_Buffer(ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?, 32)::geometry)::geography',
            [$longitud, $latitud, $radioMetros],
        ];
    }

    private function validar(float $latitud, float $longitud): void
    {
        $this->contexto->idRequerido();

        if ($latitud < -90 || $latitud > 90 || $longitud < -180 || $longitud > 180) {
            throw new InvalidArgumentException('Coordenadas fuera de rango.');
        }
    }
}
