<?php

namespace Database\Factories\Originacion;

use App\Dominios\Originacion\Modelos\Prospecto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Requiere empresa en contexto. Datos aleatorios (nunca fijos).
 *
 * @extends Factory<Prospecto>
 */
class ProspectoFactory extends Factory
{
    protected $model = Prospecto::class;

    public function definition(): array
    {
        return [
            'nombre_completo' => fake()->firstName().' '.fake()->lastName(),
            'telefono_cifrado' => fake()->numerify('55########'),
            'correo_cifrado' => fake()->unique()->safeEmail(),
            'origen' => fake()->randomElement(['referido', 'campana', 'sucursal', 'web']),
            'estado' => 'nuevo',
        ];
    }
}
