<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\AjusteDiaInhabil;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\ReglaQuincenal;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use DateTimeImmutable;

/**
 * Parámetros para generar las fechas de vencimiento.
 *
 * - Si no se indica $fechaPrimerPago, el ancla es el desembolso y el vencimiento k es
 *   desembolso + k periodos (en quincenal día 15/fin de mes: el primer día 15 o fin de mes
 *   estrictamente posterior al desembolso y de ahí alternando).
 * - Con $fechaPrimerPago, el vencimiento k es primerPago + (k−1) periodos.
 * - Las fechas se derivan siempre del ancla y NO de la fecha anterior ajustada,
 *   para que no haya deriva (31-ene, 28-feb, 31-mar…).
 * - $reglaFinDeMes: si el ancla es el último día de su mes, todos los vencimientos mensuales
 *   (o múltiplos) son fin de mes (30-abr → 31-may).
 */
final readonly class ConfiguracionCalendario
{
    public DateTimeImmutable $fechaDesembolso;

    public ?DateTimeImmutable $fechaPrimerPago;

    public function __construct(
        public Frecuencia $frecuencia,
        public int $plazo,
        DateTimeImmutable|string $fechaDesembolso,
        DateTimeImmutable|string|null $fechaPrimerPago = null,
        public AjusteDiaInhabil $ajusteInhabil = AjusteDiaInhabil::Ninguno,
        public ReglaQuincenal $reglaQuincenal = ReglaQuincenal::DiaQuinceYFinDeMes,
        public bool $reglaFinDeMes = true,
    ) {
        if ($plazo < 1) {
            throw new ExcepcionMotorFinanciero('El plazo debe ser al menos 1 periodo.');
        }
        $this->fechaDesembolso = Fechas::de($fechaDesembolso);
        $this->fechaPrimerPago = $fechaPrimerPago === null ? null : Fechas::de($fechaPrimerPago);
        if ($this->fechaPrimerPago !== null && $this->fechaPrimerPago <= $this->fechaDesembolso) {
            throw new ExcepcionMotorFinanciero('La fecha del primer pago debe ser posterior al desembolso.');
        }
    }
}
