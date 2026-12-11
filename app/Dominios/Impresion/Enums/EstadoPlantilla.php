<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Enums;

/**
 * Máquina de estados de la plantilla de ticket.
 *   borrador → publicada → archivada; publicada → publicada (nueva versión o vuelta atrás);
 *   archivada → publicada (restaurar una versión).
 */
enum EstadoPlantilla: string
{
    case Borrador = 'borrador';
    case Publicada = 'publicada';
    case Archivada = 'archivada';

    /** @return list<self> */
    public function transiciones(): array
    {
        return match ($this) {
            self::Borrador => [self::Publicada, self::Archivada],
            self::Publicada => [self::Publicada, self::Archivada],
            self::Archivada => [self::Publicada],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->transiciones(), true);
    }

    public function editable(): bool
    {
        return $this !== self::Archivada;
    }
}
