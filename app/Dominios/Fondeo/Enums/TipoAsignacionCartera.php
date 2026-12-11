<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Enums;

/**
 * asignado: el crédito se fondea con recursos de la fuente (Lendus «Fondo»).
 * garantia: el crédito se cede/pignora en garantía del pasivo con la fuente (aforo).
 */
enum TipoAsignacionCartera: string
{
    case Asignado = 'asignado';
    case Garantia = 'garantia';
}
