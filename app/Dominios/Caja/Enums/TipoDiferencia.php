<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum TipoDiferencia: string
{
    case Sobrante = 'sobrante';
    case Faltante = 'faltante';

    public function tipoMovimiento(): TipoMovimientoCaja
    {
        return $this === self::Sobrante ? TipoMovimientoCaja::AjusteSobrante : TipoMovimientoCaja::AjusteFaltante;
    }
}
