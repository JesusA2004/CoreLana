<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Recursos;

use App\Dominios\Organizacion\Modelos\Geocerca;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

/**
 * Incluye la geometría como GeoJSON (consulta PostGIS) solo en el detalle (`?geometria=1` o show).
 *
 * @mixin Geocerca
 */
final class RecursoGeocerca extends JsonResource
{
    public bool $conGeometria = false;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $geo = null;

        if ($this->conGeometria) {
            $geo = DB::selectOne(
                'SELECT ST_AsGeoJSON(geometria, 7) AS geometria, ST_Y(centro::geometry) AS lat, ST_X(centro::geometry) AS lng, ST_Area(geometria) AS area FROM geocercas WHERE id = ?',
                [$this->id],
            );
        }

        $attrs = $this->resource->getAttributes();

        return [
            'uuid' => $this->uuid,
            'nombre' => $this->nombre,
            'tipo' => $this->tipo->value,
            'radio_metros' => $this->radio_metros,
            'activa' => $this->activa,
            'vinculo' => $this->vinculo_tipo === null ? null : [
                'tipo' => $this->vinculo_tipo->value,
                'uuid' => $this->vinculoUuid(),
            ],
            'centro' => $geo !== null && $geo->lat !== null ? ['latitud' => (float) $geo->lat, 'longitud' => (float) $geo->lng] : null,
            'geometria' => $this->when($geo !== null, fn () => json_decode((string) $geo->geometria, true)),
            'area_m2' => $this->when($geo !== null, fn () => round((float) $geo->area, 2)),
            'distancia_metros' => $this->when(array_key_exists('distancia_metros', $attrs), fn () => round((float) $attrs['distancia_metros'], 2)),
            'creado_en' => $this->created_at?->toIso8601String(),
        ];
    }

    private function vinculoUuid(): ?string
    {
        $tabla = match ($this->vinculo_tipo?->value) {
            'sucursal' => 'sucursales',
            'nodo_operativo' => 'nodos_operativos',
            'ruta' => 'rutas',
            default => null,
        };

        if ($tabla === null || $this->vinculo_id === null) {
            return null;
        }

        try {
            $uuid = DB::table($tabla)->where('empresa_id', $this->empresa_id)->where('id', $this->vinculo_id)->value('uuid');
        } catch (QueryException) {
            return null;
        }

        return $uuid === null ? null : (string) $uuid;
    }
}
