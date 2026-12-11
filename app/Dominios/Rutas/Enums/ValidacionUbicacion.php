<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Validación de la ubicación de una visita contra el domicilio registrado (evidencia, no prueba). */
enum ValidacionUbicacion: string
{
    case DentroRadio = 'dentro_radio';
    case FueraRadio = 'fuera_radio';
    case SinReferencia = 'sin_referencia';
    case SinUbicacion = 'sin_ubicacion';
}
