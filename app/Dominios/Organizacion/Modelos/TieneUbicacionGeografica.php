<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Columna `ubicacion` geography(Point,4326) + columnas generadas `latitud`/`longitud`.
 *
 * fijarUbicacion() deja la coordenada pendiente y, al guardar el modelo, se escribe con
 * una sentencia PostGIS con parámetros enlazados (misma transacción que el save).
 * Las coordenadas se leen de las columnas generadas tras refrescar. Nunca se expone el WKB.
 *
 * @mixin Model
 */
trait TieneUbicacionGeografica
{
    /** @var array{0: float, 1: float}|false|null  null = sin cambio, false = borrar */
    private array|false|null $ubicacionPendiente = null;

    public static function bootTieneUbicacionGeografica(): void
    {
        static::saved(function (Model $modelo): void {
            /** @var static $modelo */
            $modelo->escribirUbicacionPendiente();
        });
    }

    public function fijarUbicacion(?float $latitud, ?float $longitud): void
    {
        if ($latitud === null || $longitud === null) {
            $this->ubicacionPendiente = false;

            return;
        }

        self::validarCoordenadas($latitud, $longitud);
        $this->ubicacionPendiente = [$latitud, $longitud];
    }

    public static function validarCoordenadas(float $latitud, float $longitud): void
    {
        if ($latitud < -90 || $latitud > 90 || $longitud < -180 || $longitud > 180) {
            throw new InvalidArgumentException('Coordenadas fuera de rango (latitud ±90, longitud ±180).');
        }
    }

    private function escribirUbicacionPendiente(): void
    {
        if ($this->ubicacionPendiente === null) {
            return;
        }

        $tabla = $this->getTable();

        if ($this->ubicacionPendiente === false) {
            DB::update("UPDATE {$tabla} SET ubicacion = NULL WHERE id = ?", [$this->getKey()]);
        } else {
            [$lat, $lng] = $this->ubicacionPendiente;
            DB::update("UPDATE {$tabla} SET ubicacion = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?", [$lng, $lat, $this->getKey()]);
        }

        $this->ubicacionPendiente = null;
    }
}
