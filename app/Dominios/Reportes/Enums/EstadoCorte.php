<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Enums;

/**
 * abierto → cerrando → cerrado. Un corte cerrado es inmutable (trigger reportes_cortes_validar) y
 * NUNCA se reabre: las correcciones van en el siguiente corte (corte correctivo).
 * `cerrando` es reanudable: si el cierre falla a la mitad, el comando lo retoma con el mismo instante.
 */
enum EstadoCorte: string
{
    case Abierto = 'abierto';
    case Cerrando = 'cerrando';
    case Cerrado = 'cerrado';

    /**
     * @return list<self>
     */
    public function siguientes(): array
    {
        return match ($this) {
            self::Abierto => [self::Cerrando],
            self::Cerrando => [self::Cerrado],
            self::Cerrado => [],
        };
    }

    public function puedeIrA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }
}
