<?php

namespace App\Dominios\Tesoreria\Enums;

enum MedioTraslado: string
{
    case Transferencia = 'transferencia';
    case Efectivo = 'efectivo';
    case Cheque = 'cheque';
    case Deposito = 'deposito';
}
