<?php

namespace Database\Factories;

use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\Productos\Enums\EstadoVersion;
use App\Dominios\Productos\Enums\TipoMoratorio;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Borrador de versión. Requiere empresa en contexto. El estado `completa()` produce una
 * configuración publicable mínima (sin políticas: créelas con PoliticaProducto o use las acciones).
 *
 * @extends Factory<VersionProducto>
 */
class VersionProductoFactory extends Factory
{
    protected $model = VersionProducto::class;

    public function definition(): array
    {
        return [
            'producto_crediticio_id' => ProductoCrediticio::factory(),
            'numero_version' => 1,
            'estado' => EstadoVersion::Borrador,
        ];
    }

    public function completa(): static
    {
        return $this->state(fn () => [
            'moneda' => 'MXN',
            'monto_minimo' => '1000.00',
            'monto_maximo' => '20000.00',
            'plazo_minimo' => 4,
            'plazo_maximo' => 52,
            'frecuencias' => ['semanal', 'quincenal', 'mensual'],
            'metodo_amortizacion' => MetodoAmortizacion::CuotaNivelada,
            'convencion_dias' => ConvencionDias::Periodica,
            'tasa_base_anual' => '0.960000000000',
            'tipo_moratorio' => TipoMoratorio::FactorOrdinaria,
            'factor_moratorio' => '1.500000000000',
            'iva_tasa' => '0.160000000000',
            'iva_sobre_interes' => true,
            'iva_sobre_moratorios' => true,
            'orden_prelacion' => ['iva_interes_moratorio', 'interes_moratorio', 'iva_interes_ordinario', 'interes_ordinario', 'capital'],
        ]);
    }
}
