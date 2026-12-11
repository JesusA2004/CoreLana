<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Enums;

/** Destino de un renglón de prorrateo de gasto compartido. */
enum TipoDestinoProrrateo: string
{
    case Usuario = 'usuario';
    case Ruta = 'ruta';
    case Sucursal = 'sucursal';
}
