<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\TipoGeocerca;
use App\Dominios\Organizacion\Enums\VinculoGeocerca;
use App\Dominios\Organizacion\Modelos\Geocerca;
use App\Dominios\Organizacion\Servicios\ServicioGeocercas;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Alta/edición de geocerca.
 *  - círculo: centro (lat/lng) + radio_metros; se guarda centro, radio y el polígono ST_Buffer.
 *  - polígono: GeoJSON Polygon o MultiPolygon en [lng, lat] (SRID 4326); se valida con ST_IsValid.
 */
final class GuardarGeocerca
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array{nombre?: string, tipo?: string, latitud?: float|null, longitud?: float|null, radio_metros?: float|null, geometria?: array<string, mixed>|null, activa?: bool}  $datos
     */
    public function ejecutar(?Geocerca $geocerca, array $datos, ?VinculoGeocerca $vinculoTipo = null, ?int $vinculoId = null, bool $cambiarVinculo = false): Geocerca
    {
        return DB::transaction(function () use ($geocerca, $datos, $vinculoTipo, $vinculoId, $cambiarVinculo): Geocerca {
            $nueva = $geocerca === null;
            $tipo = isset($datos['tipo']) ? TipoGeocerca::from($datos['tipo']) : $geocerca?->tipo;

            if ($tipo === null) {
                throw new InvalidArgumentException('Falta el tipo de geocerca.');
            }

            $cambiaForma = $nueva || isset($datos['tipo']) || array_key_exists('geometria', $datos)
                || array_key_exists('radio_metros', $datos) || array_key_exists('latitud', $datos);

            [$expresion, $parametros, $centro, $radio] = $cambiaForma ? $this->forma($tipo, $datos) : [null, [], null, null];

            $antes = $nueva ? null : $geocerca->only(['nombre', 'tipo', 'radio_metros', 'activa', 'vinculo_tipo', 'vinculo_id']);
            $geocerca ??= new Geocerca(['activa' => true]);
            $geocerca->fill(array_intersect_key($datos, array_flip(['nombre', 'activa'])));
            $geocerca->tipo = $tipo;

            if ($nueva || $cambiarVinculo) {
                $geocerca->vinculo_tipo = $vinculoTipo;
                $geocerca->vinculo_id = $vinculoId;
            }

            if ($cambiaForma) {
                $geocerca->radio_metros = $radio === null ? null : number_format($radio, 2, '.', '');
                // Valores provisionales válidos para NOT NULL/CHECK; se reemplazan enseguida (misma
                // transacción) con sentencias PostGIS de parámetros enlazados.
                $geocerca->setAttribute('centro', $centro === null ? null : new Expression("'SRID=4326;POINT(0 0)'::geography"));
                $geocerca->setAttribute('geometria', new Expression("'MULTIPOLYGON EMPTY'::geography"));
            }

            $geocerca->save();

            if ($cambiaForma && $expresion !== null) {
                DB::update("UPDATE geocercas SET geometria = {$expresion} WHERE id = ?", [...$parametros, $geocerca->id]);

                if ($centro !== null) {
                    DB::update('UPDATE geocercas SET centro = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?', [$centro[1], $centro[0], $geocerca->id]);
                }
            }

            $geocerca->refresh();
            $this->auditoria->registrar($nueva ? 'organizacion.geocerca.creada' : 'organizacion.geocerca.editada', $geocerca, $antes,
                $geocerca->only(['nombre', 'tipo', 'radio_metros', 'activa', 'vinculo_tipo', 'vinculo_id']));

            return $geocerca;
        });
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{0: string, 1: list<mixed>, 2: array{0: float, 1: float}|null, 3: float|null}
     */
    private function forma(TipoGeocerca $tipo, array $datos): array
    {
        if ($tipo === TipoGeocerca::Circulo) {
            $lat = $datos['latitud'] ?? null;
            $lng = $datos['longitud'] ?? null;
            $radio = $datos['radio_metros'] ?? null;

            if (! is_numeric($lat) || ! is_numeric($lng) || ! is_numeric($radio) || (float) $radio <= 0) {
                throw new InvalidArgumentException('Un círculo requiere latitud, longitud y radio_metros > 0.');
            }

            [$sql, $params] = ServicioGeocercas::expresionCirculo((float) $lat, (float) $lng, (float) $radio);

            return [$sql, $params, [(float) $lat, (float) $lng], (float) $radio];
        }

        $geometria = $datos['geometria'] ?? null;

        if (! is_array($geometria) || ! in_array($geometria['type'] ?? null, ['Polygon', 'MultiPolygon'], true)) {
            throw new InvalidArgumentException('Un polígono requiere geometria GeoJSON de tipo Polygon o MultiPolygon.');
        }

        $json = json_encode($geometria, JSON_THROW_ON_ERROR);

        try {
            $valida = DB::selectOne('SELECT ST_IsValid(ST_GeomFromGeoJSON(?)) AS valida', [$json]);
        } catch (QueryException) {
            throw new InvalidArgumentException('GeoJSON inválido.');
        }

        if (! ($valida->valida ?? false)) {
            throw new InvalidArgumentException('El polígono no es válido (autointersección o anillo abierto).');
        }

        return ['ST_Multi(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326))::geography', [$json], null, null];
    }
}
