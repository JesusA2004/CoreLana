<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

/** Destino posterior del efectivo resguardado (se registra una sola vez). */
enum DestinoEntrega: string
{
    case Resguardo = 'resguardo';
    case DepositoBancario = 'deposito_bancario';
    case Transferencia = 'transferencia';
}
