<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Enums;

/** validada (vista previa) → aplicando (lotes en cola) → terminada | fallida. */
enum EstadoImportacionPago: string
{
    case Validada = 'validada';
    case Aplicando = 'aplicando';
    case Terminada = 'terminada';
    case Fallida = 'fallida';
}
