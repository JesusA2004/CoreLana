<?php

namespace App\Dominios\Originacion\Enums;

/**
 * Sugerencia del pre-scoring automático. NUNCA es una decisión: la aprobación siempre
 * la toma una persona (o comité) con facultades, y la sugerencia no la habilita.
 */
enum DecisionSugerida: string
{
    case Aprobar = 'aprobar';
    case Revisar = 'revisar';
    case Rechazar = 'rechazar';

    /** La más severa de las dos (rechazar > revisar > aprobar). */
    public function peor(self $otra): self
    {
        return $this->severidad() >= $otra->severidad() ? $this : $otra;
    }

    private function severidad(): int
    {
        return match ($this) {
            self::Aprobar => 0,
            self::Revisar => 1,
            self::Rechazar => 2,
        };
    }
}
