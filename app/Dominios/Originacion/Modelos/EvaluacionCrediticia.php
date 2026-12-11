<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Originacion\Enums\DecisionSugerida;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Evaluación crediticia inmutable. decision_sugerida (la más severa entre el pre-scoring propio y el
 * motor de políticas de Riesgos) es SIEMPRE una sugerencia.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property int $numero
 * @property int $evaluado_por
 * @property int|null $parametros_evaluacion_id
 * @property BigDecimal $ingreso_total_mensual
 * @property BigDecimal $egreso_total_mensual
 * @property BigDecimal $ingreso_disponible_mensual
 * @property Frecuencia $frecuencia
 * @property BigDecimal $cuota_periodica
 * @property BigDecimal $cuota_mensual_equivalente
 * @property BigDecimal $ratio_maximo_cuota_ingreso
 * @property bool $incluir_deudas_en_egresos
 * @property BigDecimal $capacidad_pago_mensual
 * @property BigDecimal|null $ratio_cuota_ingreso
 * @property bool $cumple_capacidad
 * @property int $puntaje_total
 * @property int $puntaje_minimo_sugerir_aprobar
 * @property DecisionSugerida $decision_reglas
 * @property DecisionSugerida $decision_sugerida
 * @property int $evaluacion_riesgo_id
 * @property int $politica_riesgo_id
 * @property string $politica_riesgo_clave
 * @property int $politica_riesgo_version
 * @property DecisionSugerida $resultado_riesgo
 * @property list<array{clave: string, variable: string, operador: string, umbral: string, observado: string|null, resultado: string, explicacion: string}> $motivos_riesgo
 * @property int|null $score_buro
 * @property int|null $consulta_buro_id
 * @property CarbonImmutable $evaluado_en
 */
class EvaluacionCrediticia extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'evaluaciones_crediticias';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'ingreso_total_mensual' => CastDecimal::class.':2',
            'egreso_total_mensual' => CastDecimal::class.':2',
            'ingreso_disponible_mensual' => CastDecimal::class.':2',
            'frecuencia' => Frecuencia::class,
            'cuota_periodica' => CastDecimal::class.':2',
            'cuota_mensual_equivalente' => CastDecimal::class.':2',
            'ratio_maximo_cuota_ingreso' => CastDecimal::class.':12',
            'incluir_deudas_en_egresos' => 'boolean',
            'capacidad_pago_mensual' => CastDecimal::class.':2',
            'ratio_cuota_ingreso' => CastDecimal::class.':12',
            'cumple_capacidad' => 'boolean',
            'puntaje_total' => 'integer',
            'puntaje_minimo_sugerir_aprobar' => 'integer',
            'decision_reglas' => DecisionSugerida::class,
            'decision_sugerida' => DecisionSugerida::class,
            'resultado_riesgo' => DecisionSugerida::class,
            'motivos_riesgo' => 'array',
            'evaluacion_riesgo_id' => 'integer',
            'politica_riesgo_id' => 'integer',
            'politica_riesgo_version' => 'integer',
            'score_buro' => 'integer',
            'consulta_buro_id' => 'integer',
            'evaluado_en' => 'datetime',
        ];
    }

    /** @return HasMany<ResultadoReglaEvaluacion, $this> */
    public function resultadosReglas(): HasMany
    {
        return $this->hasMany(ResultadoReglaEvaluacion::class, 'evaluacion_crediticia_id');
    }
}
