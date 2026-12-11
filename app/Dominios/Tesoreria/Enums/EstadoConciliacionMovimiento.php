<?php

namespace App\Dominios\Tesoreria\Enums;

/** Estado derivado de un movimiento bancario (los movimientos son inmutables). */
enum EstadoConciliacionMovimiento: string
{
    case Pendiente = 'pendiente';
    case Conciliado = 'conciliado';
    case Excepcion = 'excepcion';
}
