<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Datos;

use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Models\User;

/**
 * Pago recibido en banco a partir de un movimiento bancario (abono) de Tesorería. El crédito se toma
 * de creditoUuid o se resuelve por la referencia de pago (MOD97) del movimiento; sin coincidencia el
 * pago queda en revisión (nunca se pierde). Un movimiento genera a lo sumo un pago (idempotente).
 * canal: banco (por defecto) | conciliacion | app | nomina.
 */
final readonly class DatosPagoBancario
{
    public function __construct(
        public string $movimientoBancarioUuid,
        public ?User $operador = null,
        public ?string $creditoUuid = null,
        public string $medioCodigo = 'deposito_referenciado',
        public string $canal = 'banco',
        public string $operacion = 'pago_contrato',
        public EstrategiaExcedente $estrategiaExcedente = EstrategiaExcedente::PagoAdelantado,
    ) {}
}
