<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Métricas de días de un crédito a una fecha de referencia F (función pura). Definiciones
 * (docs/creditos.md §5; dias_atraso y dias_mora PENDIENTES DE CONFIRMAR contra un archivo real de Lendus):
 *
 *  - dias_vencido = F − fecha_vencimiento de la cuota vigente MÁS ANTIGUA con saldo > 0 y
 *    fecha_vencimiento < F; 0 si no hay. Columna oficial de buckets en Reportes («Días Vencido»).
 *  - dias_atraso  = F − fecha_vencimiento de la cuota más antigua con saldo > 0 cuya fecha_limite
 *    (vencimiento + días de tolerancia del producto) ya pasó (fecha_limite < F); 0 si no hay.
 *    Igual a dias_vencido cuando la tolerancia es 0; durante la tolerancia vale 0.
 *  - dias_mora    = F − fecha_vencimiento de la cuota más antigua con CAPITAL pendiente vencido
 *    (base del interés moratorio); 0 si solo hay intereses/cargos atrasados.
 *  - tramo_mora   = 0 | 1-30 | 31-60 | 61-90 | 91-120 | >120 según dias_vencido.
 */
final class MetricasDias
{
    /**
     * @param  iterable<array{fecha_vencimiento: CarbonImmutable, fecha_limite: CarbonImmutable, saldo: BigDecimal, saldo_capital: BigDecimal}>  $cuotas
     * @return array{dias_vencido: int, dias_atraso: int, dias_mora: int, tramo_mora: string}
     */
    public static function calcular(iterable $cuotas, CarbonImmutable $fecha): array
    {
        $vencido = null;
        $atraso = null;
        $mora = null;
        foreach ($cuotas as $c) {
            if (! $c['saldo']->isPositive() || $c['fecha_vencimiento']->greaterThanOrEqualTo($fecha)) {
                continue;
            }
            $dias = (int) $c['fecha_vencimiento']->diffInDays($fecha);
            $vencido = max($vencido ?? 0, $dias);
            if ($c['fecha_limite']->lessThan($fecha)) {
                $atraso = max($atraso ?? 0, $dias);
            }
            if ($c['saldo_capital']->isPositive()) {
                $mora = max($mora ?? 0, $dias);
            }
        }

        $vencido ??= 0;

        return [
            'dias_vencido' => $vencido,
            'dias_atraso' => $atraso ?? 0,
            'dias_mora' => $mora ?? 0,
            'tramo_mora' => self::tramo($vencido),
        ];
    }

    public static function tramo(int $dias): string
    {
        return match (true) {
            $dias <= 0 => '0',
            $dias <= 30 => '1-30',
            $dias <= 60 => '31-60',
            $dias <= 90 => '61-90',
            $dias <= 120 => '91-120',
            default => '>120',
        };
    }
}
