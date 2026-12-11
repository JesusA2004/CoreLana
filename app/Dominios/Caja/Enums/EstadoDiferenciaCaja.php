<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

/**
 * registrada ──► justificada (aclarada) ──► autorizada ──► contabilizada (caja.diferencia).
 * La autorización y la contabilización ocurren en la misma transacción.
 */
enum EstadoDiferenciaCaja: string
{
    case Registrada = 'registrada';
    case Justificada = 'justificada';
    case Autorizada = 'autorizada';
    case Contabilizada = 'contabilizada';

    public function resuelta(): bool
    {
        return $this === self::Autorizada || $this === self::Contabilizada;
    }
}
