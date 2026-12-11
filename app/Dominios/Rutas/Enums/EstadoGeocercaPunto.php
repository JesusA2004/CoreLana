<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Resultado de evaluar un punto contra el área permitida de la ruta. */
enum EstadoGeocercaPunto: string
{
    case Dentro = 'dentro';
    case Fuera = 'fuera';
    case BajaPrecision = 'baja_precision';
    case SinArea = 'sin_area';
}
