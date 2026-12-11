<?php

namespace App\Dominios\Tesoreria\Contratos;

use App\Dominios\Tesoreria\Servicios\ContextoCreditoDepositoNulo;
use Illuminate\Container\Attributes\Bind;

/**
 * Puerto hacia Créditos: sucursal y producto de un crédito, para resolver su cuenta de depósito.
 *
 * Implementación por defecto: ContextoCreditoDepositoNulo (null = crédito desconocido) hasta que
 * Créditos registre la suya con $app->bind(ContextoCreditoDeposito::class, ...).
 */
#[Bind(ContextoCreditoDepositoNulo::class)]
interface ContextoCreditoDeposito
{
    /**
     * @return array{sucursal_id: int|null, producto_id: int|null, credito_uuid: string|null}|null
     */
    public function contexto(int $creditoId): ?array;
}
