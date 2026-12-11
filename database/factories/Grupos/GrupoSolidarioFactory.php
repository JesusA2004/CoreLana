<?php

namespace Database\Factories\Grupos;

use App\Dominios\Grupos\Enums\EstadoGrupo;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Organizacion\Modelos\Sucursal;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Requiere empresa en contexto. Crea el grupo directamente (sin folio ni auditoría): para pruebas de
 * lectura; los flujos de negocio usan ServicioGrupos::formar().
 *
 * @extends Factory<GrupoSolidario>
 */
class GrupoSolidarioFactory extends Factory
{
    protected $model = GrupoSolidario::class;

    public function definition(): array
    {
        return [
            'nombre' => 'Grupo '.fake()->word(),
            'sucursal_id' => fn () => Sucursal::factory()->create()->id,
            'dia_reunion' => 2,
            'hora_reunion' => '10:00',
            'ciclo_actual' => 0,
            'estado' => EstadoGrupo::Formacion,
            'fecha_formacion' => '2026-01-05',
            'garantia_solidaria' => true,
            'garantia_cruzada' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (GrupoSolidario $grupo): void {
            if (empty($grupo->getAttribute('clave'))) {
                $grupo->setAttribute('clave', 'GS-'.Str::upper(Str::random(8)));
            }
        });
    }
}
