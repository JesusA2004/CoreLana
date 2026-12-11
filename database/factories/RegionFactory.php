<?php

namespace Database\Factories;

use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Modelos\Region;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Requiere empresa en contexto (PerteneceAEmpresa asigna empresa_id).
 *
 * @extends Factory<Region>
 */
class RegionFactory extends Factory
{
    protected $model = Region::class;

    public function definition(): array
    {
        return [
            'clave' => 'R-'.Str::upper(Str::random(6)),
            'nombre' => 'Región '.fake()->city(),
            'estado' => EstadoUnidad::Activa,
        ];
    }
}
