<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Enums;

/** Alias estables del vínculo polimórfico de una geocerca (no nombres de clase). */
enum VinculoGeocerca: string
{
    case Sucursal = 'sucursal';
    case NodoOperativo = 'nodo_operativo';
    case Ruta = 'ruta';
}
