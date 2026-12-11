<?php

namespace Database\Factories\Contabilidad;

use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Requiere empresa en contexto (PerteneceAEmpresa asigna empresa_id).
 *
 * @extends Factory<CatalogoContable>
 */
class CatalogoContableFactory extends Factory
{
    protected $model = CatalogoContable::class;

    public function definition(): array
    {
        return [
            'nombre' => 'Catálogo de prueba',
            'version' => fake()->unique()->numberBetween(1, 1_000_000),
            'vigente' => false,
            'es_plantilla' => false,
        ];
    }

    public function vigente(): static
    {
        return $this->state(['vigente' => true]);
    }
}
