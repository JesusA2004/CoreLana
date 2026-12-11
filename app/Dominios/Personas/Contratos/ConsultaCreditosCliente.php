<?php

namespace App\Dominios\Personas\Contratos;

use App\Dominios\Personas\Servicios\ConsultaCreditosClienteNula;
use Illuminate\Container\Attributes\Bind;

/**
 * Puerto hacia el dominio Créditos: ¿el cliente tiene al menos un crédito vigente
 * (activo o desembolsado)? Requisito para emitir invitaciones de registro QR.
 *
 * Implementación por defecto: ConsultaCreditosClienteNula (siempre false) hasta que
 * Créditos registre la suya con $app->bind(ConsultaCreditosCliente::class, ...),
 * que tiene prioridad sobre el atributo #[Bind].
 */
#[Bind(ConsultaCreditosClienteNula::class)]
interface ConsultaCreditosCliente
{
    public function tieneCreditoVigente(int $clienteId): bool;
}
