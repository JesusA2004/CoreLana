<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;

/**
 * Resultado del recálculo por abono anticipado.
 *
 * $interesAlAbono: interés del saldo anterior desde el inicio del periodo hasta la fecha del
 * abono (ya incluido en el interés de la primera cuota nueva; se informa por separado).
 * $cuotas: cuotas que sustituyen a las pendientes (vacío si el abono liquida el saldo).
 */
final readonly class ResultadoPrepago
{
    /**
     * @param  list<Cuota>  $cuotas
     */
    public function __construct(
        public BigDecimal $saldoAnterior,
        public BigDecimal $abonoCapital,
        public BigDecimal $saldoNuevo,
        public BigDecimal $interesAlAbono,
        public array $cuotas,
        public ?BigDecimal $cuotaNivelada,
        public ?BigDecimal $capitalPorPeriodo,
        public int $cuotasEliminadas,
    ) {}
}
