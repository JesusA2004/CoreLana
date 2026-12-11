<?php

namespace App\Dominios\Contabilidad\Enums;

/**
 * Acciones registradas en el historial cierres_contables (inmutable).
 */
enum AccionPeriodo: string
{
    case Apertura = 'apertura';
    case InicioCierre = 'inicio_cierre';
    case CancelacionCierre = 'cancelacion_cierre';
    case Cierre = 'cierre';
    case Reapertura = 'reapertura';
}
