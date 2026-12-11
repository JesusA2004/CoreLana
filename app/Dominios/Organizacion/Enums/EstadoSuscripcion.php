<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Enums;

enum EstadoSuscripcion: string
{
    case Prueba = 'prueba';
    case Activa = 'activa';
    case Suspendida = 'suspendida';
    case Cancelada = 'cancelada';
    case Vencida = 'vencida';

    public function permiteOperar(): bool
    {
        return in_array($this, [self::Prueba, self::Activa], true);
    }
}
