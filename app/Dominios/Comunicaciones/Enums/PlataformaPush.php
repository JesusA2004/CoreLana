<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Enums;

enum PlataformaPush: string
{
    case Android = 'android';
    case Ios = 'ios';
    /** Navegador (Web Push vía FCM: bloque webpush con enlace). */
    case Web = 'web';
}
