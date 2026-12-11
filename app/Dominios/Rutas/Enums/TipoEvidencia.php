<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Tipo de evidencia de visita. */
enum TipoEvidencia: string
{
    case Foto = 'foto';
    case Firma = 'firma';
    case Documento = 'documento';
}
