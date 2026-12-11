<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Tipos de alerta temprana de riesgo.
 */
enum TipoAlertaRiesgo: string
{
    case Concentracion = 'concentracion';
    case AtrasoCreciente = 'atraso_creciente';
    case MultiplesCreditos = 'multiples_creditos';
    case GarantiaCruzada = 'garantia_cruzada';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
