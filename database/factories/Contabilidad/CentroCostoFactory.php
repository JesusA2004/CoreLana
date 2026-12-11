<?php

namespace Database\Factories\Contabilidad;

use App\Dominios\Contabilidad\Modelos\CentroCosto;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CentroCosto>
 */
class CentroCostoFactory extends Factory
{
    protected $model = CentroCosto::class;

    public function definition(): array
    {
        return [
            'clave' => 'CC-'.Str::upper(Str::random(6)),
            'nombre' => 'Centro '.fake()->word(),
            'activo' => true,
        ];
    }
}
