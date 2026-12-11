<?php

namespace Database\Factories\Caja;

use App\Dominios\Caja\Enums\EstadoCaja;
use App\Dominios\Caja\Enums\TipoCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Requiere empresa en contexto. Por omisión crea una sucursal nueva.
 *
 * @extends Factory<Caja>
 */
class CajaFactory extends Factory
{
    protected $model = Caja::class;

    public function definition(): array
    {
        return [
            'codigo' => 'C-'.Str::upper(Str::random(6)),
            'nombre' => 'Caja '.fake()->word(),
            'tipo' => TipoCaja::Sucursal,
            'sucursal_id' => fn () => Sucursal::factory()->create()->id,
            'moneda' => 'MXN',
            'fondo_fijo' => '0.00',
            'tolerancia_diferencia' => '0.00',
            'permite_pagos' => true,
            'permite_desembolsos' => true,
            'una_sesion_por_usuario' => true,
            'requiere_dispositivo_autorizado' => false,
            'cuenta_contable_efectivo' => '1.1.01',
            'estado' => EstadoCaja::Activa,
        ];
    }

    public function enSucursal(Sucursal $sucursal): static
    {
        return $this->state(fn () => ['sucursal_id' => $sucursal->id]);
    }

    public function enNodo(NodoOperativo $nodo): static
    {
        return $this->state(fn () => ['sucursal_id' => $nodo->sucursal_id, 'nodo_operativo_id' => $nodo->id]);
    }
}
