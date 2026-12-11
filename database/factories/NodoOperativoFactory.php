<?php

namespace Database\Factories;

use App\Dominios\Organizacion\Enums\EstadoOperativoNodo;
use App\Dominios\Organizacion\Enums\TipoBaseNodo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\TipoNodo;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Requiere empresa en contexto. Crea (o reutiliza) el tipo de nodo "fijo" de la empresa.
 *
 * @extends Factory<NodoOperativo>
 */
class NodoOperativoFactory extends Factory
{
    protected $model = NodoOperativo::class;

    public function definition(): array
    {
        return [
            'sucursal_id' => fn () => Sucursal::factory()->create()->id,
            'tipo_nodo_id' => fn () => TipoNodo::query()->firstOrCreate(['clave' => 'fijo'], [
                'nombre' => 'Nodo fijo', 'tipo_base' => TipoBaseNodo::Fijo, 'es_movil' => false, 'requiere_geocerca' => false, 'activo' => true,
            ])->id,
            'codigo' => 'N-'.Str::upper(Str::random(6)),
            'nombre' => 'Nodo '.fake()->streetName(),
            'estado_operativo' => EstadoOperativoNodo::Activo,
        ];
    }

    public function enSucursal(Sucursal $sucursal): static
    {
        return $this->state(fn () => ['sucursal_id' => $sucursal->id]);
    }
}
