<?php

namespace App\Dominios\Productos\Enums;

use Brick\Math\RoundingMode;

/**
 * Modo de redondeo monetario configurado por versión de producto.
 */
enum ModoRedondeo: string
{
    case HalfUp = 'half_up';
    case HalfEven = 'half_even';
    case Up = 'up';
    case Down = 'down';
    case Ceiling = 'ceiling';
    case Floor = 'floor';

    public function aBrick(): RoundingMode
    {
        return match ($this) {
            self::HalfUp => RoundingMode::HalfUp,
            self::HalfEven => RoundingMode::HalfEven,
            self::Up => RoundingMode::Up,
            self::Down => RoundingMode::Down,
            self::Ceiling => RoundingMode::Ceiling,
            self::Floor => RoundingMode::Floor,
        };
    }
}
