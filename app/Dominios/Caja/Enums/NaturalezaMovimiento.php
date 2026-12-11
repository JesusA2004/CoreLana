<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum NaturalezaMovimiento: string
{
    case Entrada = 'entrada';
    case Salida = 'salida';

    public function contraria(): self
    {
        return $this === self::Entrada ? self::Salida : self::Entrada;
    }
}
