<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Enums;

/** web = sesión de navegador (tabla sessions); app = token Sanctum ligado a dispositivo. */
enum TipoSesion: string
{
    case Web = 'web';
    case App = 'app';
}
