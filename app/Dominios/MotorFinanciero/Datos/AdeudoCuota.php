<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use App\Dominios\MotorFinanciero\Servicios\Montos;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Saldo pendiente por concepto de una cuota (instantánea a una fecha). Lo arma el dominio
 * Créditos/Pagos con lo exigible no pagado; el motor no consulta la BD.
 */
final readonly class AdeudoCuota
{
    public DateTimeImmutable $fechaVencimiento;

    /**
     * @param  list<AdeudoConcepto>  $conceptos
     */
    public function __construct(
        public int $numeroCuota,
        DateTimeImmutable|string $fechaVencimiento,
        public array $conceptos,
    ) {
        $this->fechaVencimiento = Fechas::de($fechaVencimiento);
    }

    /**
     * Adeudo completo de una cuota de la tabla (nada pagado).
     */
    public static function desdeCuota(Cuota $cuota): self
    {
        $conceptos = [
            new AdeudoConcepto(TipoConcepto::Capital, $cuota->capital),
            new AdeudoConcepto(TipoConcepto::InteresOrdinario, $cuota->interes),
            new AdeudoConcepto(TipoConcepto::IvaInteresOrdinario, $cuota->ivaInteres),
        ];
        foreach ($cuota->conceptos as $mc) {
            $conceptos[] = new AdeudoConcepto($mc->tipo, $mc->monto, $mc->codigo);
            $tipoIva = $mc->tipo->tipoIva();
            if ($tipoIva !== null) {
                $conceptos[] = new AdeudoConcepto($tipoIva, $mc->iva, 'iva_'.$mc->codigo);
            }
        }

        return new self($cuota->numero, $cuota->fechaVencimiento, $conceptos);
    }

    public function montoTipo(TipoConcepto $tipo): BigDecimal
    {
        $total = Montos::cero();
        foreach ($this->conceptos as $c) {
            if ($c->tipo === $tipo) {
                $total = $total->plus($c->monto);
            }
        }

        return $total;
    }

    public function total(): BigDecimal
    {
        $total = Montos::cero();
        foreach ($this->conceptos as $c) {
            $total = $total->plus($c->monto);
        }

        return $total;
    }
}
