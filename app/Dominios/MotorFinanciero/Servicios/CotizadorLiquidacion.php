<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Datos\CotizacionLiquidacion;
use App\Dominios\MotorFinanciero\Datos\MontoConcepto;
use App\Dominios\MotorFinanciero\Datos\ResultadoMoratorio;
use App\Dominios\MotorFinanciero\Datos\SolicitudLiquidacion;
use App\Dominios\MotorFinanciero\Enums\BaseCalculoConcepto;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;

/**
 * Cotización de liquidación anticipada total a una fecha (función pura).
 */
final readonly class CotizadorLiquidacion
{
    public function __construct(
        private CalculadoraDevengo $devengo = new CalculadoraDevengo,
        private CalculadoraMoratorio $moratorio = new CalculadoraMoratorio,
    ) {}

    public function cotizar(SolicitudLiquidacion $s): CotizacionLiquidacion
    {
        $cero = Montos::cero();
        $red = $s->redondeo;

        $capitalVigente = $cero;
        $interes = $cero;
        $cuota = $s->cuotaEnCurso;
        if ($cuota !== null) {
            if ($s->fecha < $cuota->fechaInicio || $s->fecha > $cuota->fechaVencimiento) {
                throw new ExcepcionMotorFinanciero('La fecha de liquidación no está en el periodo de la cuota en curso.');
            }
            $capitalVigente = $s->saldoCapitalVigente ?? $cuota->saldoInicial;
            if ($s->interesCompletoPeriodo) {
                $interes = $cuota->interes;
            } else {
                $devengo = $this->devengo->devengarSobreSaldo(
                    $capitalVigente,
                    $s->tasaAnual,
                    $s->convencion,
                    $s->frecuencia,
                    $cuota->fechaInicio,
                    $cuota->fechaVencimiento,
                    $s->fecha,
                );
                $interes = $red->interes->aplicar($devengo->acumulado);
            }
        }
        $ivaInteres = $s->ivaSobreInteres ? $red->iva->aplicar($interes->multipliedBy($s->tasaIva)) : $cero;

        $vencidos = $cero;
        foreach ($s->adeudosVencidos as $adeudo) {
            if ($adeudo->fechaVencimiento > $s->fecha) {
                throw new ExcepcionMotorFinanciero("La cuota {$adeudo->numeroCuota} no está vencida a la fecha de liquidación.");
            }
            $vencidos = $vencidos->plus($adeudo->total());
        }

        $moratorio = $s->moratorio === null
            ? new ResultadoMoratorio([], $cero, $cero)
            : $this->moratorio->calcular($s->adeudosVencidos, $s->moratorio, $s->fechaMoratorioDesde ?? Fechas::de('1900-01-01'), $s->fecha);

        $penalizaciones = [];
        foreach ($s->penalizaciones as $c) {
            $exacto = match ($c->base) {
                BaseCalculoConcepto::MontoFijo => $c->valor,
                BaseCalculoConcepto::PorcentajeSaldoInsoluto => $capitalVigente->multipliedBy($c->valor),
                BaseCalculoConcepto::PorcentajeMonto => ($s->montoOriginal ?? throw new ExcepcionMotorFinanciero('La penalización sobre monto requiere el monto original.'))->multipliedBy($c->valor),
            };
            $monto = $c->redondeo->aplicar($exacto);
            $iva = $c->causaIva ? $red->iva->aplicar($monto->multipliedBy($s->tasaIva)) : $cero;
            $penalizaciones[] = new MontoConcepto($c->codigo, $c->tipo, $monto, $iva);
        }

        $total = $capitalVigente->plus($interes)->plus($ivaInteres)->plus($vencidos)->plus($moratorio->total());
        foreach ($penalizaciones as $pen) {
            $total = $total->plus($pen->total());
        }

        return new CotizacionLiquidacion($s->fecha, $capitalVigente, $interes, $ivaInteres, $vencidos, $moratorio, $penalizaciones, $total);
    }
}
