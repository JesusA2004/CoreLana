<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Enums;

enum TipoAlertaCobranza: string
{
    case PromesaIncumplida = 'promesa_incumplida';
    case ConvenioRoto = 'convenio_roto';
    case TramoMora = 'tramo_mora';
    case SinGestiones = 'sin_gestiones';
}
