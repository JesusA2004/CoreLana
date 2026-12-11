<?php

namespace App\Dominios\Productos\Enums;

/**
 * Máquina de estados del producto.
 *
 *   borrador --(publicar primera versión)--> activo
 *   activo <--> suspendido   (suspendido: no se originan créditos nuevos)
 *   borrador | activo | suspendido --> retirado (terminal)
 *
 * Los créditos existentes nunca se ven afectados por el estado del producto.
 */
enum EstadoProducto: string
{
    case Borrador = 'borrador';
    case Activo = 'activo';
    case Suspendido = 'suspendido';
    case Retirado = 'retirado';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Borrador => [self::Activo, self::Retirado],
            self::Activo => [self::Suspendido, self::Retirado],
            self::Suspendido => [self::Activo, self::Retirado],
            self::Retirado => [],
        };
    }

    public function puedeTransitarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }

    public function permiteOriginar(): bool
    {
        return $this === self::Activo;
    }
}
