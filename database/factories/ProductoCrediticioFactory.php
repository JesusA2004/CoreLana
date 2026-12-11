<?php

namespace Database\Factories;

use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Enums\TipoProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Requiere empresa en contexto (PerteneceAEmpresa).
 *
 * @extends Factory<ProductoCrediticio>
 */
class ProductoCrediticioFactory extends Factory
{
    protected $model = ProductoCrediticio::class;

    public function definition(): array
    {
        return [
            'clave' => 'PROD-'.Str::upper(Str::random(6)),
            'nombre' => 'Crédito '.fake()->word(),
            'descripcion' => null,
            'tipo' => TipoProducto::Individual,
            'con_garantia' => false,
            'requiere_autorizacion_dual' => false,
            'estado' => EstadoProducto::Borrador,
        ];
    }
}
