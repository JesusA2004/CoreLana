<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use App\Dominios\MotorFinanciero\Servicios\Montos;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Regla de tasa condicional de una versión de producto.
 *
 * Semántica de condiciones (null = no restringe):
 *  - montoMinimo  ≤ monto  ≤ montoMaximo         (ambos INCLUSIVOS)
 *  - plazoMinimo  ≤ plazo  ≤ plazoMaximo         (INCLUSIVOS, en número de cuotas)
 *  - cicloMinimo  ≤ ciclo  ≤ cicloMaximo         (INCLUSIVOS)
 *  - vigenteDesde ≤ fecha  ≤ vigenteHasta        (INCLUSIVOS)
 *  - frecuencias / segmentos / sucursales: el valor del contexto debe estar en la lista.
 *    Si la regla restringe y el contexto no trae el dato (null), la regla NO aplica.
 * Prioridad: menor número = mayor prioridad. Empates: menor id (enteros numéricamente y antes
 * que ids de texto; ids de texto por strcmp).
 */
final readonly class ReglaTasa
{
    public BigDecimal $tasaAnual;

    public ?BigDecimal $tasaMoratoriaAnual;

    public ?BigDecimal $montoMinimo;

    public ?BigDecimal $montoMaximo;

    public ?DateTimeImmutable $vigenteDesde;

    public ?DateTimeImmutable $vigenteHasta;

    /**
     * @param  list<Frecuencia>|null  $frecuencias
     * @param  list<string>|null  $segmentos
     * @param  list<int|string>|null  $sucursales
     */
    public function __construct(
        public int|string $id,
        public int $prioridad,
        BigDecimal|string|int $tasaAnual,
        BigDecimal|string|int|null $tasaMoratoriaAnual = null,
        BigDecimal|string|int|null $montoMinimo = null,
        BigDecimal|string|int|null $montoMaximo = null,
        public ?int $plazoMinimo = null,
        public ?int $plazoMaximo = null,
        public ?array $frecuencias = null,
        public ?int $cicloMinimo = null,
        public ?int $cicloMaximo = null,
        public ?array $segmentos = null,
        public ?array $sucursales = null,
        DateTimeImmutable|string|null $vigenteDesde = null,
        DateTimeImmutable|string|null $vigenteHasta = null,
    ) {
        $this->tasaAnual = Montos::exacto($tasaAnual, Decimal::ESCALA_TASA, 'tasa anual');
        $this->tasaMoratoriaAnual = $tasaMoratoriaAnual === null ? null : Montos::exacto($tasaMoratoriaAnual, Decimal::ESCALA_TASA, 'tasa moratoria');
        $this->montoMinimo = $montoMinimo === null ? null : Montos::dinero($montoMinimo, 'monto mínimo');
        $this->montoMaximo = $montoMaximo === null ? null : Montos::dinero($montoMaximo, 'monto máximo');
        $this->vigenteDesde = $vigenteDesde === null ? null : Fechas::de($vigenteDesde);
        $this->vigenteHasta = $vigenteHasta === null ? null : Fechas::de($vigenteHasta);

        if ($this->tasaAnual->isNegative()) {
            throw new ExcepcionMotorFinanciero("La regla [{$id}] tiene tasa negativa.");
        }
        if ($this->montoMinimo !== null && $this->montoMaximo !== null && $this->montoMinimo->isGreaterThan($this->montoMaximo)) {
            throw new ExcepcionMotorFinanciero("La regla [{$id}] tiene rango de monto invertido.");
        }
        if ($plazoMinimo !== null && $plazoMaximo !== null && $plazoMinimo > $plazoMaximo) {
            throw new ExcepcionMotorFinanciero("La regla [{$id}] tiene rango de plazo invertido.");
        }
        if ($cicloMinimo !== null && $cicloMaximo !== null && $cicloMinimo > $cicloMaximo) {
            throw new ExcepcionMotorFinanciero("La regla [{$id}] tiene rango de ciclo invertido.");
        }
        if ($this->vigenteDesde !== null && $this->vigenteHasta !== null && $this->vigenteDesde > $this->vigenteHasta) {
            throw new ExcepcionMotorFinanciero("La regla [{$id}] tiene vigencia invertida.");
        }
    }
}
