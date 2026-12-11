<?php

namespace Database\Factories\Fondeo;

use App\Dominios\Fondeo\Enums\EstadoLineaFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Modelos\LineaFondeo;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Requiere empresa en contexto. Por omisión crea su fuente; vigencia 2026 completa.
 *
 * @extends Factory<LineaFondeo>
 */
class LineaFondeoFactory extends Factory
{
    protected $model = LineaFondeo::class;

    public function definition(): array
    {
        return [
            'fuente_fondeo_id' => fn () => FuenteFondeo::factory()->create()->id,
            'folio' => 'LF-'.Str::upper(Str::random(8)),
            'moneda' => 'MXN',
            'revolvente' => false,
            'monto_autorizado' => '1000000.00',
            'vigente_desde' => '2026-01-01',
            'vigente_hasta' => '2026-12-31',
            'estado' => EstadoLineaFondeo::Activa,
        ];
    }
}
