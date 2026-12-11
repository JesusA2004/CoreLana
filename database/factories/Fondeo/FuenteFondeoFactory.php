<?php

namespace Database\Factories\Fondeo;

use App\Dominios\Fondeo\Enums\EstadoFuenteFondeo;
use App\Dominios\Fondeo\Enums\GarantiaFondeo;
use App\Dominios\Fondeo\Enums\TipoFuenteFondeo;
use App\Dominios\Fondeo\Enums\TipoTasaFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Requiere empresa en contexto. Por omisión: línea bancaria activa, tasa pasiva 12 % real/360, sin criterios.
 *
 * @extends Factory<FuenteFondeo>
 */
class FuenteFondeoFactory extends Factory
{
    protected $model = FuenteFondeo::class;

    public function definition(): array
    {
        return [
            'clave' => 'F-'.Str::upper(Str::random(6)),
            'nombre' => 'Fondeador '.fake()->company(),
            'tipo' => TipoFuenteFondeo::LineaBancaria,
            'estado' => EstadoFuenteFondeo::Activa,
            'moneda' => 'MXN',
            'tipo_tasa' => TipoTasaFondeo::Fija,
            'tasa_pasiva_anual' => '0.120000000000',
            'convencion_dias' => 'real_360',
            'comision_apertura' => '0',
            'comision_disposicion' => '0',
            'comision_no_disposicion' => '0',
            'garantia_requerida' => GarantiaFondeo::Ninguna,
            'prioridad' => 100,
        ];
    }

    public function capitalPropio(): static
    {
        return $this->state(['tipo' => TipoFuenteFondeo::CapitalPropio, 'tasa_pasiva_anual' => null, 'prioridad' => 1000]);
    }
}
