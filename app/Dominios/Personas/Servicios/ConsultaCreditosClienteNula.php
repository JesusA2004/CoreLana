<?php

namespace App\Dominios\Personas\Servicios;

use App\Dominios\Personas\Contratos\ConsultaCreditosCliente;

/**
 * Implementación por defecto mientras no existe el dominio Créditos: falla cerrado
 * (nadie puede recibir invitación de registro sin crédito vigente comprobable).
 */
final class ConsultaCreditosClienteNula implements ConsultaCreditosCliente
{
    public function tieneCreditoVigente(int $clienteId): bool
    {
        return false;
    }
}
