<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use App\Dominios\MotorFinanciero\Servicios\Montos;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Datos para cotizar la liquidación anticipada total a una fecha.
 *
 * $cuotaEnCurso:      cuota cuyo periodo contiene la fecha (inicio < fecha ≤ vencimiento) y que no
 *                     tiene pagos; null si no hay cuota vigente (todo vencido).
 * $saldoCapitalVigente: capital no vencido; null = saldo inicial de la cuota en curso.
 * $adeudosVencidos:   todo lo exigible no pagado de cuotas ya vencidas (incluye su capital).
 * $penalizaciones:    conceptos por liquidación anticipada (MontoFijo o PorcentajeSaldoInsoluto
 *                     sobre el capital vigente; PorcentajeMonto requiere $montoOriginal).
 * $interesCompletoPeriodo: true = se cobra el interés completo de la cuota en curso en vez del devengado.
 */
final readonly class SolicitudLiquidacion
{
    public DateTimeImmutable $fecha;

    public BigDecimal $tasaAnual;

    public BigDecimal $tasaIva;

    public ?BigDecimal $saldoCapitalVigente;

    public ?BigDecimal $montoOriginal;

    public ?DateTimeImmutable $fechaMoratorioDesde;

    public ConfiguracionRedondeo $redondeo;

    /**
     * @param  list<AdeudoCuota>  $adeudosVencidos
     * @param  list<ConceptoConfigurado>  $penalizaciones
     */
    public function __construct(
        DateTimeImmutable|string $fecha,
        public ?Cuota $cuotaEnCurso,
        public array $adeudosVencidos,
        BigDecimal|string|int $tasaAnual,
        public ConvencionDias $convencion,
        public Frecuencia $frecuencia,
        BigDecimal|string|int $tasaIva = 0,
        public bool $ivaSobreInteres = true,
        public ?ParametrosMoratorio $moratorio = null,
        DateTimeImmutable|string|null $fechaMoratorioDesde = null,
        public array $penalizaciones = [],
        BigDecimal|string|int|null $saldoCapitalVigente = null,
        BigDecimal|string|int|null $montoOriginal = null,
        public bool $interesCompletoPeriodo = false,
        ?ConfiguracionRedondeo $redondeo = null,
    ) {
        $this->fecha = Fechas::de($fecha);
        $this->tasaAnual = Montos::exacto($tasaAnual, Decimal::ESCALA_TASA, 'tasa anual');
        $this->tasaIva = Montos::exacto($tasaIva, Decimal::ESCALA_TASA, 'tasa de IVA');
        $this->saldoCapitalVigente = $saldoCapitalVigente === null ? null : Montos::dinero($saldoCapitalVigente, 'saldo vigente');
        $this->montoOriginal = $montoOriginal === null ? null : Montos::dinero($montoOriginal, 'monto original');
        $this->fechaMoratorioDesde = $fechaMoratorioDesde === null ? null : Fechas::de($fechaMoratorioDesde);
        $this->redondeo = $redondeo ?? new ConfiguracionRedondeo;
    }
}
