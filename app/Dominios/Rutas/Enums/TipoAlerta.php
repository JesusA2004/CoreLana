<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Tipos de alerta de rastreo. */
enum TipoAlerta: string
{
    case FueraDeRuta = 'fuera_de_ruta';
    case VelocidadImposible = 'velocidad_imposible';
    case UbicacionSimulada = 'ubicacion_simulada';
    case Inactividad = 'inactividad';
}
