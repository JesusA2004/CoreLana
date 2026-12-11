<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Enums;

enum EstadoEjecucion: string
{
    case EnProceso = 'en_proceso';
    case Completada = 'completada';
    case Fallida = 'fallida';
    case Omitida = 'omitida';
}
