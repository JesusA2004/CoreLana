<?php

namespace Database\Factories;

use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Modelos\Zona;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Requiere empresa en contexto.
 *
 * @extends Factory<Zona>
 */
class ZonaFactory extends Factory
{
    protected $model = Zona::class;

    public function definition(): array
    {
        return [
            'region_id' => null,
            'clave' => 'Z-'.Str::upper(Str::random(6)),
            'nombre' => 'Zona '.fake()->city(),
            'estado' => EstadoUnidad::Activa,
        ];
    }
}
