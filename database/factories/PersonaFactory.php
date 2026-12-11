<?php

namespace Database\Factories;

use App\Dominios\Personas\Enums\EstadoPersona;
use App\Dominios\Personas\Enums\TipoPersona;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\PersonaFisica;
use App\Dominios\Personas\Servicios\HasherPii;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Persona física con su fila en personas_fisicas. Requiere empresa en contexto.
 *
 * @extends Factory<Persona>
 */
class PersonaFactory extends Factory
{
    protected $model = Persona::class;

    public function definition(): array
    {
        $nombre = fake()->firstName().' '.fake()->lastName().' '.fake()->lastName();

        return [
            'tipo' => TipoPersona::Fisica,
            'nombre_completo' => $nombre,
            'nombre_completo_busqueda' => HasherPii::nombreBusqueda($nombre),
            'estado' => EstadoPersona::Activa,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Persona $persona): void {
            if ($persona->tipo !== TipoPersona::Fisica) {
                return;
            }
            $partes = explode(' ', $persona->nombre_completo);
            PersonaFisica::create([
                'persona_id' => $persona->id,
                'nombres' => $partes[0],
                'primer_apellido' => $partes[1] ?? 'X',
                'segundo_apellido' => $partes[2] ?? null,
                'fecha_nacimiento' => fake()->date('Y-m-d', '-20 years'),
            ]);
        });
    }
}
