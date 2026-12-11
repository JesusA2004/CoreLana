<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Contratos\ContextoCreditoDeposito;

/** Sin dominio Créditos todavía: ningún crédito es conocido (falla cerrado). */
final class ContextoCreditoDepositoNulo implements ContextoCreditoDeposito
{
    public function contexto(int $creditoId): ?array
    {
        return null;
    }
}
