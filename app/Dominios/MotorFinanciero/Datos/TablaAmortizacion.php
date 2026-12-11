<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;

/**
 * Resultado del generador de tablas.
 *
 * $montoSolicitado:  monto del crédito pedido por el cliente.
 * $principal:        capital que se amortiza (= solicitado + cargos financiados con su IVA).
 * $desembolsoNeto:   lo que recibe el cliente (= solicitado − cargos descontados con su IVA).
 * $cuotaNivelada:    pago periódico nivelado calculado (solo CuotaNivelada; con cuotaIncluyeIva
 *                    es capital+interés+IVA de interés), null en los demás métodos.
 * $capitalPorPeriodo: capital constante calculado (solo CapitalConstante / InteresGlobal).
 */
final readonly class TablaAmortizacion
{
    /**
     * @param  list<Cuota>  $cuotas
     * @param  list<CargoInicialCalculado>  $cargosIniciales
     */
    public function __construct(
        public BigDecimal $montoSolicitado,
        public BigDecimal $principal,
        public BigDecimal $desembolsoNeto,
        public array $cuotas,
        public array $cargosIniciales,
        public ?BigDecimal $cuotaNivelada,
        public ?BigDecimal $capitalPorPeriodo,
        public TotalesTabla $totales,
    ) {}

    public function cuota(int $numero): Cuota
    {
        foreach ($this->cuotas as $c) {
            if ($c->numero === $numero) {
                return $c;
            }
        }

        throw new \OutOfBoundsException("No existe la cuota {$numero}.");
    }
}
