<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Datos\AdeudoCuota;
use App\Dominios\MotorFinanciero\Datos\MoratorioCuota;
use App\Dominios\MotorFinanciero\Datos\ParametrosMoratorio;
use App\Dominios\MotorFinanciero\Datos\ResultadoMoratorio;
use App\Dominios\MotorFinanciero\Enums\BaseMoratorio;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;

/**
 * Interés moratorio diario sobre cuotas vencidas, en un rango de fechas (función pura).
 *
 * Para cada cuota: inicio = max(desde, fechaVencimiento); días = hasta − inicio (si > 0).
 * La mora empieza a correr el día siguiente al vencimiento. La base se considera constante
 * en el rango: si hubo pagos parciales, el llamador debe partir el rango en cada pago.
 */
final class CalculadoraMoratorio
{
    /**
     * @param  list<AdeudoCuota>  $adeudos
     */
    public function calcular(array $adeudos, ParametrosMoratorio $p, DateTimeImmutable|string $desde, DateTimeImmutable|string $hasta): ResultadoMoratorio
    {
        $desde = Fechas::de($desde);
        $hasta = Fechas::de($hasta);
        if ($hasta < $desde) {
            throw new ExcepcionMotorFinanciero('El rango del moratorio está invertido.');
        }

        $convencion = $p->convencion === ConvencionDias::Periodica ? ConvencionDias::Real360 : $p->convencion;
        $detalle = [];
        $totalInteres = Montos::cero();
        $totalIva = Montos::cero();

        foreach ($adeudos as $adeudo) {
            $inicio = Fechas::maxima($desde, $adeudo->fechaVencimiento);
            if ($inicio >= $hasta) {
                continue;
            }
            $base = $this->base($adeudo, $p->base);
            if (! $base->isPositive()) {
                continue;
            }
            $dias = CalculadoraTasa::dias($convencion, $inicio, $hasta);

            if ($p->capitalizable) {
                $tasaDiaria = $p->tasaAnualEfectiva->dividedBy(
                    CalculadoraTasa::baseAnualDiaria($convencion, (int) $inicio->format('Y')),
                    Decimal::ESCALA_INTERMEDIA,
                    RoundingMode::HalfEven,
                );
                $factor = Montos::potencia(BigDecimal::one()->plus($tasaDiaria), max($dias, 0), Decimal::ESCALA_INTERMEDIA + 10)->minus(1);
                $exacto = $base->multipliedBy($factor);
            } else {
                $exacto = $base->multipliedBy(CalculadoraTasa::tasaPeriodo($p->tasaAnualEfectiva, $convencion, Frecuencia::Diaria, $inicio, $hasta));
            }

            $interes = $p->redondeo->aplicar($exacto);
            $iva = $p->causaIva ? $p->redondeoIva->aplicar($interes->multipliedBy($p->tasaIva)) : Montos::cero();

            $detalle[] = new MoratorioCuota($adeudo->numeroCuota, $base, $inicio, $hasta, $dias, $interes, $iva);
            $totalInteres = $totalInteres->plus($interes);
            $totalIva = $totalIva->plus($iva);
        }

        return new ResultadoMoratorio($detalle, $totalInteres, $totalIva);
    }

    private function base(AdeudoCuota $adeudo, BaseMoratorio $base): BigDecimal
    {
        if ($base === BaseMoratorio::CapitalVencido) {
            return $adeudo->montoTipo(TipoConcepto::Capital);
        }

        $total = Montos::cero();
        foreach ($adeudo->conceptos as $c) {
            if ($c->tipo->esIva() || $c->tipo === TipoConcepto::InteresMoratorio) {
                continue;
            }
            $total = $total->plus($c->monto);
        }

        return $total;
    }
}
