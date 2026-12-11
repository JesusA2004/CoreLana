<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;

/**
 * Conversión de tasa anual nominal a tasa del periodo según la convención de días.
 * Resultado con escala intermedia (20), redondeo HalfEven.
 *
 *  - Periodica:  anual / periodosPorAño × fracción
 *  - Treinta360: anual × días30E/360 / 360
 *  - Real360:    anual × díasReales / 360
 *  - Real365:    anual × díasReales / 365
 *  - RealReal:   anual × Σ (días del tramo en el año a / días del año a)   (Actual/Actual ISDA)
 */
final class CalculadoraTasa
{
    public static function tasaPeriodo(
        BigDecimal $tasaAnual,
        ConvencionDias $convencion,
        Frecuencia $frecuencia,
        DateTimeImmutable $inicio,
        DateTimeImmutable $fin,
        ?BigDecimal $fraccion = null,
    ): BigDecimal {
        if ($tasaAnual->isNegative()) {
            throw new ExcepcionMotorFinanciero('La tasa anual no puede ser negativa.');
        }
        if ($fin < $inicio) {
            throw new ExcepcionMotorFinanciero('El fin del periodo es anterior a su inicio.');
        }

        $escala = Decimal::ESCALA_INTERMEDIA;

        return match ($convencion) {
            ConvencionDias::Periodica => $tasaAnual
                ->multipliedBy($fraccion ?? BigDecimal::one())
                ->dividedBy($frecuencia->periodosPorAnio(), $escala, RoundingMode::HalfEven),
            ConvencionDias::Treinta360 => $tasaAnual
                ->multipliedBy(Fechas::dias30E360($inicio, $fin))
                ->dividedBy(360, $escala, RoundingMode::HalfEven),
            ConvencionDias::Real360 => $tasaAnual
                ->multipliedBy(Fechas::diasEntre($inicio, $fin))
                ->dividedBy(360, $escala, RoundingMode::HalfEven),
            ConvencionDias::Real365 => $tasaAnual
                ->multipliedBy(Fechas::diasEntre($inicio, $fin))
                ->dividedBy(365, $escala, RoundingMode::HalfEven),
            ConvencionDias::RealReal => $tasaAnual
                ->multipliedBy(self::fraccionAnioRealReal($inicio, $fin))
                ->toScale($escala, RoundingMode::HalfEven),
        };
    }

    /**
     * Días del periodo según la convención (30E/360 para Treinta360; reales en las demás).
     */
    public static function dias(ConvencionDias $convencion, DateTimeImmutable $inicio, DateTimeImmutable $fin): int
    {
        return $convencion === ConvencionDias::Treinta360
            ? Fechas::dias30E360($inicio, $fin)
            : Fechas::diasEntre($inicio, $fin);
    }

    /**
     * Fracción de año Actual/Actual (ISDA): cada tramo se divide entre los días de su año.
     */
    public static function fraccionAnioRealReal(DateTimeImmutable $inicio, DateTimeImmutable $fin): BigDecimal
    {
        $total = BigDecimal::zero();
        $cursor = Fechas::de($inicio);
        $fin = Fechas::de($fin);
        while ($cursor < $fin) {
            $anio = (int) $cursor->format('Y');
            $inicioSiguiente = Fechas::de(sprintf('%04d-01-01', $anio + 1));
            $corte = Fechas::minima($inicioSiguiente, $fin);
            $total = $total->plus(
                BigDecimal::of(Fechas::diasEntre($cursor, $corte))
                    ->dividedBy(Fechas::diasDelAnio($anio), Decimal::ESCALA_INTERMEDIA + 5, RoundingMode::HalfEven)
            );
            $cursor = $corte;
        }

        return $total->toScale(Decimal::ESCALA_INTERMEDIA + 5, RoundingMode::HalfEven);
    }

    /**
     * Divisor anual para cálculos diarios (moratorio). Periodica y 30/360 usan 360.
     */
    public static function baseAnualDiaria(ConvencionDias $convencion, int $anio): int
    {
        return match ($convencion) {
            ConvencionDias::Real365 => 365,
            ConvencionDias::RealReal => Fechas::diasDelAnio($anio),
            default => 360,
        };
    }
}
