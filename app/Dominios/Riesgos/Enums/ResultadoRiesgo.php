<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Resultado de una evaluación de riesgo. Mismos valores que Originación (DecisionSugerida):
 * aprobar | revisar | rechazar. Nunca decide por sí solo: es una recomendación con motivos.
 */
enum ResultadoRiesgo: string
{
    case Aprobar = 'aprobar';
    case Revisar = 'revisar';
    case Rechazar = 'rechazar';

    public function peso(): int
    {
        return match ($this) {
            self::Aprobar => 0,
            self::Revisar => 1,
            self::Rechazar => 2,
        };
    }

    /** El más severo de los dos. */
    public function peor(self $otro): self
    {
        return $otro->peso() > $this->peso() ? $otro : $this;
    }

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
