<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Datos\DevengoDia;
use App\Dominios\MotorFinanciero\Datos\DevengoPeriodo;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use DateTimeImmutable;

/**
 * Devengo diario de interés ordinario para contabilidad (escala 12, NUMERIC(30,12)).
 *
 * El acumulado al día d se calcula directamente (no sumando diarios redondeados) y el
 * diario es la diferencia de acumulados: Σ diarios = acumulado, sin deriva.
 *
 *  - devengarLineal: reparte el interés programado de la cuota en línea recta por días
 *    reales; al vencimiento el acumulado es EXACTAMENTE el interés de la tabla (concilia).
 *  - devengarSobreSaldo: saldo × tasa del tramo (inicio, día] según convención; para
 *    Periodica usa la fracción días_transcurridos / días_del_periodo.
 */
final class CalculadoraDevengo
{
    public function devengarLineal(
        BigDecimal $interesPeriodo,
        DateTimeImmutable $inicio,
        DateTimeImmutable $vencimiento,
        DateTimeImmutable|string $fechaCorte,
    ): DevengoPeriodo {
        $diasPeriodo = Fechas::diasEntre($inicio, $vencimiento);
        if ($diasPeriodo <= 0) {
            throw new ExcepcionMotorFinanciero('Periodo de devengo sin días.');
        }

        return $this->construir($inicio, $vencimiento, Fechas::de($fechaCorte), fn (int $d): BigDecimal => $interesPeriodo
            ->multipliedBy($d)
            ->dividedBy($diasPeriodo, Decimal::ESCALA_ACUMULADO, RoundingMode::HalfEven));
    }

    public function devengarSobreSaldo(
        BigDecimal $saldo,
        BigDecimal $tasaAnual,
        ConvencionDias $convencion,
        Frecuencia $frecuencia,
        DateTimeImmutable $inicio,
        DateTimeImmutable $vencimiento,
        DateTimeImmutable|string $fechaCorte,
    ): DevengoPeriodo {
        $diasPeriodo = Fechas::diasEntre($inicio, $vencimiento);
        if ($diasPeriodo <= 0) {
            throw new ExcepcionMotorFinanciero('Periodo de devengo sin días.');
        }

        return $this->construir($inicio, $vencimiento, Fechas::de($fechaCorte), function (int $d) use ($saldo, $tasaAnual, $convencion, $frecuencia, $inicio, $diasPeriodo): BigDecimal {
            $fecha = Fechas::sumarDias($inicio, $d);
            $fraccion = BigDecimal::of($d)->dividedBy($diasPeriodo, Decimal::ESCALA_INTERMEDIA, RoundingMode::HalfEven);
            $tasa = CalculadoraTasa::tasaPeriodo($tasaAnual, $convencion, $frecuencia, $inicio, $fecha, $fraccion);

            return $saldo->multipliedBy($tasa)->toScale(Decimal::ESCALA_ACUMULADO, RoundingMode::HalfEven);
        });
    }

    /**
     * @param  Closure(int): BigDecimal  $acumuladoAlDia
     */
    private function construir(DateTimeImmutable $inicio, DateTimeImmutable $vencimiento, DateTimeImmutable $corte, Closure $acumuladoAlDia): DevengoPeriodo
    {
        $fin = Fechas::minima($corte, $vencimiento);
        $dias = max(0, Fechas::diasEntre($inicio, $fin));

        $diario = [];
        $anterior = BigDecimal::zero()->toScale(Decimal::ESCALA_ACUMULADO);
        for ($d = 1; $d <= $dias; $d++) {
            $acumulado = $acumuladoAlDia($d)->toScale(Decimal::ESCALA_ACUMULADO);
            $diario[] = new DevengoDia(Fechas::sumarDias($inicio, $d), $acumulado->minus($anterior), $acumulado);
            $anterior = $acumulado;
        }

        return new DevengoPeriodo($inicio, Fechas::maxima($inicio, $fin), $dias, $anterior, $diario);
    }
}
