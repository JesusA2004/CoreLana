<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Originacion\Datos\ResultadoCapacidadPago;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Fórmula de capacidad de pago (explícita; parámetros configurables por empresa/producto en
 * parametros_evaluacion). Montos mensuales declarados en el estudio socioeconómico:
 *
 *   ingreso_total      = ingreso_principal + otros_ingresos
 *   egreso_total       = gastos_familiares + renta_vivienda + otros_egresos (+ pagos_deudas si incluir_deudas)
 *   ingreso_disponible = ingreso_total − egreso_total
 *   cuota_mensual      = cuota_periodica × periodos_por_año / 12       (HalfUp a centavos)
 *   capacidad_pago     = max(0, ingreso_disponible) × ratio_maximo      (HalfUp a centavos)
 *   ratio_cuota_ingreso= cuota_mensual / ingreso_disponible             (escala 12; null si disponible ≤ 0)
 *   cumple             = ingreso_disponible > 0 y cuota_mensual ≤ capacidad_pago
 *
 * La cuota periódica es la MAYOR cuota total de la tabla simulada por el Motor (incluye IVA y
 * conceptos periódicos): criterio conservador.
 */
final class EvaluadorCapacidadPago
{
    /**
     * @param  array{ingreso_principal: BigDecimal, otros_ingresos: BigDecimal, gastos_familiares: BigDecimal, renta_vivienda: BigDecimal, pagos_deudas: BigDecimal, otros_egresos: BigDecimal}  $declarado
     */
    public function evaluar(array $declarado, BigDecimal $cuotaPeriodica, Frecuencia $frecuencia, BigDecimal $ratioMaximo, bool $incluirDeudas): ResultadoCapacidadPago
    {
        $ingreso = $declarado['ingreso_principal']->plus($declarado['otros_ingresos']);
        $egreso = $declarado['gastos_familiares']->plus($declarado['renta_vivienda'])->plus($declarado['otros_egresos']);
        if ($incluirDeudas) {
            $egreso = $egreso->plus($declarado['pagos_deudas']);
        }
        $disponible = $ingreso->minus($egreso);

        $cuotaMensual = $cuotaPeriodica->multipliedBy($frecuencia->periodosPorAnio())
            ->dividedBy(12, Decimal::ESCALA_MONTO, RoundingMode::HalfUp);
        $capacidad = Decimal::max($disponible, BigDecimal::zero())->multipliedBy($ratioMaximo)
            ->toScale(Decimal::ESCALA_MONTO, RoundingMode::HalfUp);
        $ratio = $disponible->isPositive() ? Decimal::dividir($cuotaMensual, $disponible, Decimal::ESCALA_TASA) : null;

        return new ResultadoCapacidadPago(
            ingresoTotal: $ingreso->toScale(2),
            egresoTotal: $egreso->toScale(2),
            ingresoDisponible: $disponible->toScale(2),
            cuotaPeriodica: $cuotaPeriodica->toScale(2),
            cuotaMensual: $cuotaMensual,
            ratioMaximo: $ratioMaximo->toScale(Decimal::ESCALA_TASA),
            capacidadPago: $capacidad,
            ratioCuotaIngreso: $ratio,
            cumple: $disponible->isPositive() && $cuotaMensual->isLessThanOrEqualTo($capacidad),
        );
    }
}
