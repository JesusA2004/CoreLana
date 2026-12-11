<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Objetivo de devengo lineal de un concepto de interés ordinario (función pura, escala 12).
 *
 *   objetivo(d) = monto × (min(d, fin) − inicio) / (fin − inicio)     (0 si d ≤ inicio; monto si d ≥ fin)
 *
 *  - Cuota normal: inicio = fecha_inicio, fin = fecha_vencimiento, monto = exigible + ajustado ⇒ al
 *    vencimiento el acumulado es EXACTAMENTE el interés de la tabla (misma fórmula que
 *    CalculadoraDevengo::devengarLineal).
 *  - Cuota reemplazada o liquidada en la fecha efectiva F: se CONGELA (monto = objetivo(F), fin = F) con
 *    la misma pendiente; lo devengado después de F se compensa (ConciliadorDevengo).
 *  - Cuota nueva que sustituye a la cuota en curso: hereda lo que la reemplazada devengó hasta F
 *    (base) y devenga solo (interés − base) de F a su vencimiento ⇒ sin doble conteo ni huecos.
 */
final readonly class ObjetivoDevengo
{
    public function __construct(
        public BigDecimal $monto,
        public CarbonImmutable $inicio,
        public CarbonImmutable $fin,
        public BigDecimal $base,
    ) {}

    /**
     * Fila con exigible, ajustado, devengo_base, devengo_monto, devengo_inicio, devengo_fin (concepto)
     * y fecha_inicio, fecha_vencimiento (cuota).
     */
    public static function deFila(\stdClass $fila): self
    {
        $base = BigDecimal::of((string) ($fila->devengo_base ?? '0'));
        $monto = $fila->devengo_monto !== null
            ? BigDecimal::of((string) $fila->devengo_monto)
            : BigDecimal::of((string) $fila->exigible)->plus((string) $fila->ajustado)->minus($base);

        return new self(
            $monto,
            FechaNegocio::de((string) ($fila->devengo_inicio ?? $fila->fecha_inicio)),
            FechaNegocio::de((string) ($fila->devengo_fin ?? $fila->fecha_vencimiento)),
            $base,
        );
    }

    public function en(CarbonImmutable $fecha): BigDecimal
    {
        if (! $this->fin->greaterThan($this->inicio)) {
            return $fecha->greaterThanOrEqualTo($this->fin) ? $this->monto->toScale(Decimal::ESCALA_ACUMULADO) : Decimal::acumulado(0);
        }
        if (! $fecha->greaterThan($this->inicio)) {
            return Decimal::acumulado(0);
        }
        if ($fecha->greaterThanOrEqualTo($this->fin)) {
            return $this->monto->toScale(Decimal::ESCALA_ACUMULADO);
        }
        $dias = (int) $this->inicio->diffInDays($this->fin);
        $transcurridos = (int) $this->inicio->diffInDays($fecha);

        return $this->monto->multipliedBy($transcurridos)->dividedBy($dias, Decimal::ESCALA_ACUMULADO, RoundingMode::HalfEven);
    }

    /**
     * Parámetros congelados en F: misma pendiente hasta F y nada después.
     *
     * @return array{devengo_monto: string, devengo_fin: string}
     */
    public function congeladoEn(CarbonImmutable $f): array
    {
        $fin = $f->lessThan($this->fin) ? ($f->greaterThan($this->inicio) ? $f : $this->inicio) : $this->fin;

        return ['devengo_monto' => (string) $this->en($f), 'devengo_fin' => $fin->toDateString()];
    }
}
