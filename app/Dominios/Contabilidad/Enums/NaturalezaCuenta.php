<?php

namespace App\Dominios\Contabilidad\Enums;

/**
 * Naturaleza de la cuenta: determina el signo de su saldo.
 *  - deudora:   saldo = cargos - abonos
 *  - acreedora: saldo = abonos - cargos
 */
enum NaturalezaCuenta: string
{
    case Deudora = 'deudora';
    case Acreedora = 'acreedora';
}
