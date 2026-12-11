<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Datos\ResultadoCat;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Costo Anual Total con flujos periódicos regulares (metodología Banxico para pagos
 * periódicos iguales en tiempo):
 *
 *   A = Σ_{k=1..n} B_k / (1 + i)^k         i = TIR por periodo
 *   CAT = (1 + i)^p − 1                     p = periodos por año de la frecuencia
 *
 * A: monto efectivamente recibido (sin IVA); B_k: pagos del periodo k sin IVA.
 * Se resuelve por bisección en BigDecimal (escala 30): f(i) es estrictamente decreciente
 * para flujos de pago no negativos, por lo que la raíz es única y la bisección converge siempre.
 * PENDIENTE de validar contra la calculadora oficial de Banxico (ver docs).
 */
final class CalculadoraCat
{
    private const ESCALA = 30;

    private const MAX_ITERACIONES = 400;

    /**
     * @param  list<BigDecimal>  $pagos  B_1..B_n
     */
    public function calcular(BigDecimal $montoRecibido, array $pagos, int $periodosPorAnio): ResultadoCat
    {
        if (! $montoRecibido->isPositive() || $pagos === [] || $periodosPorAnio < 1) {
            throw new ExcepcionMotorFinanciero('Datos insuficientes para calcular el CAT.');
        }
        $suma = BigDecimal::zero();
        foreach ($pagos as $b) {
            if ($b->isNegative()) {
                throw new ExcepcionMotorFinanciero('Los pagos para el CAT no pueden ser negativos.');
            }
            $suma = $suma->plus($b);
        }

        $tolerancia = BigDecimal::of('1e-24');
        $iteraciones = 0;
        if ($suma->isEqualTo($montoRecibido)) {
            $tir = BigDecimal::zero();
        } else {
            if ($suma->isGreaterThan($montoRecibido)) {
                $lo = BigDecimal::zero();
                $hi = BigDecimal::one();
                while ($this->valorPresente($pagos, $hi)->isGreaterThan($montoRecibido)) {
                    $hi = $hi->multipliedBy(2);
                    if ($hi->isGreaterThan(1_000_000)) {
                        throw new ExcepcionMotorFinanciero('No se encontró la TIR para el CAT (flujos atípicos).');
                    }
                }
            } else {
                $hi = BigDecimal::zero();
                $lo = BigDecimal::of('-0.5');
                while ($this->valorPresente($pagos, $lo)->isLessThan($montoRecibido)) {
                    $lo = $lo->minus(1)->dividedBy(2, self::ESCALA, RoundingMode::HalfEven); // se acerca a −1
                    if ($lo->isLessThan('-0.999999999999')) {
                        throw new ExcepcionMotorFinanciero('No se encontró la TIR para el CAT (flujos atípicos).');
                    }
                }
            }

            while ($hi->minus($lo)->isGreaterThan($tolerancia) && $iteraciones < self::MAX_ITERACIONES) {
                $iteraciones++;
                $medio = $lo->plus($hi)->dividedBy(2, self::ESCALA, RoundingMode::HalfEven);
                if ($this->valorPresente($pagos, $medio)->isGreaterThan($montoRecibido)) {
                    $lo = $medio;
                } else {
                    $hi = $medio;
                }
            }
            $tir = $lo->plus($hi)->dividedBy(2, self::ESCALA, RoundingMode::HalfEven);
        }

        $cat = Montos::potencia(BigDecimal::one()->plus($tir), $periodosPorAnio, self::ESCALA)->minus(1);

        return new ResultadoCat(
            $tir->toScale(Decimal::ESCALA_TASA, RoundingMode::HalfEven),
            $cat->toScale(Decimal::ESCALA_TASA, RoundingMode::HalfEven),
            $cat->multipliedBy(100)->toScale(1, RoundingMode::HalfUp),
            $iteraciones,
        );
    }

    /**
     * @param  list<BigDecimal>  $pagos
     */
    private function valorPresente(array $pagos, BigDecimal $i): BigDecimal
    {
        $v = BigDecimal::one()->dividedBy(BigDecimal::one()->plus($i), self::ESCALA, RoundingMode::HalfEven);
        $descuento = BigDecimal::one();
        $total = BigDecimal::zero();
        foreach ($pagos as $b) {
            $descuento = $descuento->multipliedBy($v)->toScale(self::ESCALA, RoundingMode::HalfEven);
            $total = $total->plus($b->multipliedBy($descuento));
        }

        return $total;
    }
}
