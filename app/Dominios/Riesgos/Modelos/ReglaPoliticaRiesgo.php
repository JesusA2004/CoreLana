<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Dominios\Riesgos\Enums\OperadorRiesgo;
use App\Dominios\Riesgos\Enums\ResultadoRiesgo;
use App\Dominios\Riesgos\Enums\VariableRiesgo;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Regla de una política: "variable operador valor" debe cumplirse; si no, aplica resultado_incumplimiento.
 * Solo editable mientras la política está en borrador (trigger).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $politica_riesgo_id
 * @property int $orden
 * @property string $clave
 * @property VariableRiesgo $variable
 * @property OperadorRiesgo $operador
 * @property BigDecimal $valor
 * @property ResultadoRiesgo $resultado_incumplimiento
 * @property string $explicacion
 */
class ReglaPoliticaRiesgo extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'reglas_politica_riesgo';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'variable' => VariableRiesgo::class,
            'operador' => OperadorRiesgo::class,
            'valor' => CastDecimal::class.':12',
            'resultado_incumplimiento' => ResultadoRiesgo::class,
        ];
    }
}
