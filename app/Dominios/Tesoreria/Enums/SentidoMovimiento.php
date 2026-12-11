<?php

namespace App\Dominios\Tesoreria\Enums;

/** Desde el punto de vista de la cuenta bancaria: abono = entrada, cargo = salida. */
enum SentidoMovimiento: string
{
    case Abono = 'abono';
    case Cargo = 'cargo';
}
