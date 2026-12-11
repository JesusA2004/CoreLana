<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Política de reestructuras de la empresa (una fila; si no existe se usan los valores por omisión).
 *
 * @property int $id
 * @property int $empresa_id
 * @property bool $permite_capitalizar_intereses
 * @property bool $permite_capitalizar_moratorios
 * @property BigDecimal $limite_dual_condonacion
 * @property BigDecimal $limite_dual_castigo
 * @property int $dias_minimos_castigo
 * @property bool $requiere_evaluacion_riesgo
 * @property BigDecimal $ratio_capacidad_pago
 * @property int $pagos_sostenidos_requeridos
 * @property string|null $clausulas_convenio
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PoliticaReestructura extends Model
{
    use PerteneceAEmpresa;

    public const CAMPOS = [
        'permite_capitalizar_intereses', 'permite_capitalizar_moratorios', 'limite_dual_condonacion', 'limite_dual_castigo',
        'dias_minimos_castigo', 'requiere_evaluacion_riesgo', 'ratio_capacidad_pago', 'pagos_sostenidos_requeridos', 'clausulas_convenio',
    ];

    public const CLAUSULAS_POR_OMISION = "PRIMERA. {{cliente}} reconoce adeudar a {{empresa}} las cantidades señaladas en este convenio derivadas del crédito {{numero_contrato}}.\n"
        ."SEGUNDA. Las partes acuerdan modificar las condiciones de pago conforme a la nueva tabla de amortización anexa, a partir del {{fecha}}, sin que ello implique novación del crédito original.\n"
        ."TERCERA. El nuevo saldo de capital es de {{nuevo_principal}} pagadero en {{plazo}} pagos {{frecuencia}} con una tasa anual de {{tasa}} y un CAT de {{cat}} sin IVA, para fines informativos y de comparación.\n"
        .'CUARTA. Las demás estipulaciones del contrato original que no se opongan al presente convenio continúan vigentes.';

    protected $table = 'politicas_reestructura';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'permite_capitalizar_intereses' => 'boolean', 'permite_capitalizar_moratorios' => 'boolean',
            'requiere_evaluacion_riesgo' => 'boolean',
            'limite_dual_condonacion' => CastDecimal::class.':2', 'limite_dual_castigo' => CastDecimal::class.':2',
            'ratio_capacidad_pago' => CastDecimal::class.':12',
            'dias_minimos_castigo' => 'integer', 'pagos_sostenidos_requeridos' => 'integer',
        ];
    }

    /** Política vigente de la empresa en contexto (sin fila: valores por omisión, sin persistir). */
    public static function vigente(): self
    {
        /** @var self|null $p */
        $p = self::query()->first();

        return $p ?? new self([
            'permite_capitalizar_intereses' => true,
            'permite_capitalizar_moratorios' => false,
            'limite_dual_condonacion' => '0.00',
            'limite_dual_castigo' => '0.00',
            'dias_minimos_castigo' => 90,
            'requiere_evaluacion_riesgo' => true,
            'ratio_capacidad_pago' => '0.5',
            'pagos_sostenidos_requeridos' => 3,
            'clausulas_convenio' => null,
        ]);
    }
}
