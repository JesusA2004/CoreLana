<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Resultado de una regla (con su clave y versión) dentro de una evaluación.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $evaluacion_crediticia_id
 * @property int $regla_evaluacion_id
 * @property string $clave
 * @property int $version
 * @property BigDecimal|null $valor_observado
 * @property bool $cumplida
 * @property int $puntaje_aplicado
 * @property string|null $decision_sugerida
 */
class ResultadoReglaEvaluacion extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'resultados_reglas_evaluacion';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'valor_observado' => CastDecimal::class.':12',
            'cumplida' => 'boolean',
            'puntaje_aplicado' => 'integer',
        ];
    }
}
