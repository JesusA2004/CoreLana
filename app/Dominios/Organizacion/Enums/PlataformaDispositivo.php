<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Enums;

enum PlataformaDispositivo: string
{
    case Android = 'android';
    case Ios = 'ios';
    case Web = 'web';
    case Otro = 'otro';
}
