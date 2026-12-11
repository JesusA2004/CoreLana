<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Fotografía vigente de saldos del crédito (proyección del libro; solo la escribe LibroCredito).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $version
 * @property CarbonImmutable $calculado_al
 * @property BigDecimal $total_exigible
 * @property BigDecimal $total_pagado
 * @property BigDecimal $total_condonado
 * @property BigDecimal $total_ajustado
 * @property BigDecimal $saldo_total
 * @property BigDecimal $saldo_capital
 * @property BigDecimal $saldo_interes
 * @property BigDecimal $saldo_iva_interes
 * @property BigDecimal $saldo_moratorio
 * @property BigDecimal $saldo_iva_moratorio
 * @property BigDecimal $saldo_cargos
 * @property BigDecimal $saldo_iva_cargos
 * @property BigDecimal $saldo_seguros
 * @property BigDecimal $saldo_iva_seguros
 * @property BigDecimal $capital_vigente
 * @property BigDecimal $capital_atrasado
 * @property BigDecimal $saldo_pendiente
 * @property BigDecimal $saldo_atrasado
 * @property BigDecimal $saldo_vencido_mora
 * @property BigDecimal $saldo_a_favor
 * @property BigDecimal $excedente_pagado
 * @property BigDecimal $garantia_liquida_saldo
 * @property BigDecimal $interes_devengado
 * @property BigDecimal|null $saldo_liquidar
 * @property int $cuotas_totales
 * @property int $cuotas_pagadas
 * @property int $cuotas_vencidas
 * @property int $cuotas_pendientes
 * @property int|null $numero_siguiente_pago
 * @property CarbonImmutable|null $fecha_siguiente_pago
 * @property CarbonImmutable|null $fecha_primer_pago_realizado
 * @property CarbonImmutable|null $fecha_ultimo_pago
 * @property BigDecimal|null $monto_ultimo_pago
 * @property CarbonImmutable|null $fecha_ultima_transaccion
 * @property int $dias_vencido
 * @property int $dias_atraso
 * @property int $dias_mora
 * @property string $tramo_mora
 * @property CarbonImmutable|null $ultimo_devengo
 */
class SaldoCredito extends Model
{
    use PerteneceAEmpresa;

    public const CREATED_AT = null;

    public const MONTOS = [
        'total_exigible', 'total_pagado', 'total_condonado', 'total_ajustado', 'saldo_total',
        'saldo_capital', 'saldo_interes', 'saldo_iva_interes', 'saldo_moratorio', 'saldo_iva_moratorio',
        'saldo_cargos', 'saldo_iva_cargos', 'saldo_seguros', 'saldo_iva_seguros',
        'capital_vigente', 'capital_atrasado', 'saldo_pendiente', 'saldo_atrasado', 'saldo_vencido_mora',
        'saldo_a_favor', 'excedente_pagado', 'garantia_liquida_saldo',
    ];

    protected $table = 'saldos_credito';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        $casts = array_fill_keys(self::MONTOS, CastDecimal::class.':2');

        return $casts + [
            'saldo_liquidar' => CastDecimal::class.':2', 'monto_ultimo_pago' => CastDecimal::class.':2',
            'interes_devengado' => CastDecimal::class.':12',
            'calculado_al' => 'date', 'fecha_siguiente_pago' => 'date', 'fecha_primer_pago_realizado' => 'date',
            'fecha_ultimo_pago' => 'date', 'fecha_ultima_transaccion' => 'date', 'ultimo_devengo' => 'date',
            'version' => 'integer', 'cuotas_totales' => 'integer', 'cuotas_pagadas' => 'integer',
            'cuotas_vencidas' => 'integer', 'cuotas_pendientes' => 'integer', 'numero_siguiente_pago' => 'integer',
            'dias_vencido' => 'integer', 'dias_atraso' => 'integer', 'dias_mora' => 'integer',
        ];
    }
}
