<?php

namespace Database\Factories;

use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\Zona;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Requiere empresa en contexto. Usar enZona() para mantener region_id coherente.
 *
 * @extends Factory<Sucursal>
 */
class SucursalFactory extends Factory
{
    protected $model = Sucursal::class;

    public function definition(): array
    {
        return [
            'codigo' => 'S-'.Str::upper(Str::random(6)),
            'nombre' => 'Sucursal '.fake()->city(),
            'pais' => 'MX',
            'estado' => EstadoUnidad::Activa,
        ];
    }

    public function enZona(Zona $zona): static
    {
        return $this->state(fn () => ['zona_id' => $zona->id, 'region_id' => $zona->region_id]);
    }
}
