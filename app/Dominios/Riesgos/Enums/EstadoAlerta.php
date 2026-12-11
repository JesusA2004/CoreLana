<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Estado de una alerta de riesgo.
 */
enum EstadoAlerta: string
{
    case Abierta = 'abierta';
    case Atendida = 'atendida';
    case Descartada = 'descartada';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
