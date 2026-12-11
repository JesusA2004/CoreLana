<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/**
 * Estado de una cobertura: programada → activa → finalizada; programada|activa → cancelada (sin uso)
 * o finalizada (anticipada). La vigencia efectiva además exige autorización y fechas.
 */
enum EstadoCobertura: string
{
    case Programada = 'programada';
    case Activa = 'activa';
    case Finalizada = 'finalizada';
    case Cancelada = 'cancelada';

    public function puedeTransitarA(self $destino): bool
    {
        return match ($this) {
            self::Programada => in_array($destino, [self::Activa, self::Finalizada, self::Cancelada], true),
            self::Activa => in_array($destino, [self::Finalizada, self::Cancelada], true),
            default => false,
        };
    }

    public function vigenteOProgramada(): bool
    {
        return in_array($this, [self::Programada, self::Activa], true);
    }
}
