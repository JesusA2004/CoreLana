<?php

namespace App\Dominios\Productos\Enums;

/**
 * Forma de determinar la tasa moratoria: tasa anual propia o factor sobre la tasa ordinaria resuelta.
 */
enum TipoMoratorio: string
{
    case TasaAnual = 'tasa_anual';
    case FactorOrdinaria = 'factor_ordinaria';
}
