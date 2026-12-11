<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Datos\AdeudoCuota;
use App\Dominios\MotorFinanciero\Datos\AplicacionConcepto;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionPrelacion;
use App\Dominios\MotorFinanciero\Datos\ResultadoAplicacionPago;
use App\Dominios\MotorFinanciero\Enums\EstrategiaPrelacion;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;

/**
 * Prelación de pagos (cascada). Distribuye un pago entre los adeudos según la estrategia y el
 * orden de conceptos configurados. Nunca aplica más de lo adeudado a un concepto; lo que
 * sobra se devuelve como excedente. Función pura.
 *
 * Orden de cuotas: fecha de vencimiento ascendente, luego número de cuota.
 * Conceptos del mismo tipo en una cuota: en el orden en que vienen en el adeudo.
 */
final class AplicadorPagos
{
    /**
     * @param  list<AdeudoCuota>  $adeudos
     */
    public function aplicar(array $adeudos, BigDecimal|string|int $montoPago, ConfiguracionPrelacion $config): ResultadoAplicacionPago
    {
        $monto = Montos::dinero($montoPago, 'pago');
        if ($monto->isNegative()) {
            throw new ExcepcionMotorFinanciero('El monto del pago no puede ser negativo.');
        }

        usort($adeudos, fn (AdeudoCuota $a, AdeudoCuota $b): int => [Fechas::texto($a->fechaVencimiento), $a->numeroCuota] <=> [Fechas::texto($b->fechaVencimiento), $b->numeroCuota]);

        $posicion = [];
        foreach ($config->orden as $i => $tipo) {
            $posicion[$tipo->value] = $i;
        }

        // Pendientes indexados [indiceCuota][indiceConcepto]; valida que todo concepto adeudado tenga lugar en la prelación.
        $pendiente = [];
        foreach ($adeudos as $ic => $adeudo) {
            foreach ($adeudo->conceptos as $jc => $concepto) {
                if ($concepto->monto->isPositive() && ! isset($posicion[$concepto->tipo->value])) {
                    throw new ExcepcionMotorFinanciero("El concepto [{$concepto->tipo->value}] tiene adeudo pero no está en el orden de prelación.");
                }
                $pendiente[$ic][$jc] = $concepto->monto;
            }
        }

        // Secuencia de visita (indiceCuota, indiceConcepto) según la estrategia.
        $secuencia = [];
        if ($config->estrategia === EstrategiaPrelacion::PorCuota) {
            foreach ($adeudos as $ic => $adeudo) {
                foreach ($config->orden as $tipo) {
                    foreach ($adeudo->conceptos as $jc => $concepto) {
                        if ($concepto->tipo === $tipo) {
                            $secuencia[] = [$ic, $jc];
                        }
                    }
                }
            }
        } else {
            foreach ($config->orden as $tipo) {
                foreach ($adeudos as $ic => $adeudo) {
                    foreach ($adeudo->conceptos as $jc => $concepto) {
                        if ($concepto->tipo === $tipo) {
                            $secuencia[] = [$ic, $jc];
                        }
                    }
                }
            }
        }

        $restante = $monto;
        $aplicaciones = [];
        foreach ($secuencia as [$ic, $jc]) {
            if (! $restante->isPositive()) {
                break;
            }
            $debe = $pendiente[$ic][$jc];
            if (! $debe->isPositive()) {
                continue;
            }
            $aplica = Decimal::min($restante, $debe);
            $restante = $restante->minus($aplica);
            $pendiente[$ic][$jc] = $debe->minus($aplica);
            $concepto = $adeudos[$ic]->conceptos[$jc];
            $aplicaciones[] = new AplicacionConcepto($adeudos[$ic]->numeroCuota, $concepto->tipo, $concepto->codigo, $aplica, $pendiente[$ic][$jc]);
        }

        return new ResultadoAplicacionPago($monto, $aplicaciones, $monto->minus($restante), $restante);
    }
}
