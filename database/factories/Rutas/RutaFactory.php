<?php

namespace Database\Factories\Rutas;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Rutas\Enums\EstadoRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Ruta de campo sin área permitida (agregar geocerca/corredor con ServicioRutas). Requiere empresa en contexto.
 *
 * @extends Factory<Ruta>
 */
class RutaFactory extends Factory
{
    protected $model = Ruta::class;

    public function definition(): array
    {
        return [
            'clave' => 'R-'.Str::upper(Str::random(6)),
            'nombre' => 'Ruta '.fake()->streetName(),
            'sucursal_id' => fn () => Sucursal::factory()->create()->id,
            'dias_operacion' => [1, 2, 3, 4, 5, 6, 7],
            'tolerancia_metros' => '30.00',
            'radio_visita_metros' => '150.00',
            'estado' => EstadoRuta::Activa,
        ];
    }

    public function enSucursal(Sucursal $sucursal): static
    {
        return $this->state(fn () => ['sucursal_id' => $sucursal->id]);
    }
}
