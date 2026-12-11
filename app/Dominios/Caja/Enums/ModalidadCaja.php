<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum ModalidadCaja: string
{
    case Fija = 'fija';
    case Movil = 'movil';
}
