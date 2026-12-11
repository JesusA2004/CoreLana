<?php

namespace App\Dominios\Originacion\Contratos;

use App\Dominios\Originacion\Servicios\ConsultaExposicionClienteNula;
use Brick\Math\BigDecimal;
use Illuminate\Container\Attributes\Bind;

/**
 * Puerto hacia Créditos: créditos activos y exposición (saldo insoluto vigente) del cliente.
 *
 * Implementación por defecto: ConsultaExposicionClienteNula (cero créditos, exposición 0.00)
 * hasta que Créditos registre la suya con $app->bind(ConsultaExposicionCliente::class, ...),
 * que tiene prioridad sobre el atributo #[Bind].
 */
#[Bind(ConsultaExposicionClienteNula::class)]
interface ConsultaExposicionCliente
{
    public function creditosActivos(int $clienteId): int;

    /** Saldo total vigente del cliente (escala 2). */
    public function exposicion(int $clienteId): BigDecimal;
}
