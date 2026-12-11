<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

/**
 * Uso del saldo a favor del crédito (política de cartera por empresa/producto):
 *  - aplicar_siguiente_vencimiento: el comando programado corelana:creditos:aplicar-saldo-a-favor lo
 *    aplica en la fecha de vencimiento de cada cuota (clase SALDO_FAVOR, prelación del producto).
 *  - conservar: queda como saldo a favor hasta que se solicite su aplicación (API) o se devuelva.
 */
enum UsoSaldoAFavor: string
{
    case AplicarSiguienteVencimiento = 'aplicar_siguiente_vencimiento';
    case Conservar = 'conservar';
}
