<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\AjusteDiaInhabil;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Enums\ReglaQuincenal;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Solicitud del simulador. La tasa se toma de $tasaAnual o, si es null, se resuelve con
 * $reglas usando monto, plazo, frecuencia, fecha de desembolso, ciclo, segmento y sucursal.
 */
final readonly class SolicitudSimulacion
{
    public DateTimeImmutable $fechaDesembolso;

    public ?DateTimeImmutable $fechaPrimerPago;

    /**
     * @param  list<ReglaTasa>  $reglas
     * @param  list<ConceptoConfigurado>  $conceptos
     */
    public function __construct(
        public BigDecimal|string|int $monto,
        public int $plazo,
        public Frecuencia $frecuencia,
        public MetodoAmortizacion $metodo,
        DateTimeImmutable|string $fechaDesembolso,
        public BigDecimal|string|int|null $tasaAnual = null,
        public array $reglas = [],
        public ?int $ciclo = null,
        public ?string $segmento = null,
        public int|string|null $sucursal = null,
        public array $conceptos = [],
        DateTimeImmutable|string|null $fechaPrimerPago = null,
        public ConvencionDias $convencion = ConvencionDias::Periodica,
        public BigDecimal|string|int $tasaIva = 0,
        public bool $ivaSobreInteres = true,
        public ?PeriodoGracia $gracia = null,
        public ?ConfiguracionRedondeo $redondeo = null,
        public AjusteDiaInhabil $ajusteInhabil = AjusteDiaInhabil::Ninguno,
        public ReglaQuincenal $reglaQuincenal = ReglaQuincenal::DiaQuinceYFinDeMes,
        public bool $cuotaIncluyeIva = false,
        public bool $calcularCat = true,
    ) {
        $this->fechaDesembolso = Fechas::de($fechaDesembolso);
        $this->fechaPrimerPago = $fechaPrimerPago === null ? null : Fechas::de($fechaPrimerPago);
        if ($tasaAnual === null && $reglas === []) {
            throw new ExcepcionMotorFinanciero('La simulación requiere tasa anual o reglas de tasa.');
        }
    }
}
