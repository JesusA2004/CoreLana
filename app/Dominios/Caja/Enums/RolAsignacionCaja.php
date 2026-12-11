<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

/** Encargado único vigente por caja; los suplentes también pueden abrirla. */
enum RolAsignacionCaja: string
{
    case Encargado = 'encargado';
    case Suplente = 'suplente';
}
