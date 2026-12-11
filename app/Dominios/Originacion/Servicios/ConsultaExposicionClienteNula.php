<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Originacion\Contratos\ConsultaExposicionCliente;
use Brick\Math\BigDecimal;

/**
 * Sin dominio Créditos todavía: nadie tiene créditos activos. Créditos debe reemplazarla.
 */
final class ConsultaExposicionClienteNula implements ConsultaExposicionCliente
{
    public function creditosActivos(int $clienteId): int
    {
        return 0;
    }

    public function exposicion(int $clienteId): BigDecimal
    {
        return BigDecimal::zero()->toScale(2);
    }
}
