<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Enums;

/**
 * Origen de los recursos con los que se fondea la cartera.
 */
enum TipoFuenteFondeo: string
{
    case CapitalPropio = 'capital_propio';
    case LineaBancaria = 'linea_bancaria';
    case Inversionista = 'inversionista';
    case ProgramaGubernamental = 'programa_gubernamental';
    case Fideicomiso = 'fideicomiso';
    case Otro = 'otro';

    /** El capital propio no genera pasivo ni disposiciones con tabla de amortización. */
    public function generaPasivo(): bool
    {
        return $this !== self::CapitalPropio;
    }
}
