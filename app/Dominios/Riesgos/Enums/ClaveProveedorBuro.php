<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Proveedores de buró soportados (proveedores_buro.clave).
 */
enum ClaveProveedorBuro: string
{
    case BuroDeCredito = 'buro_de_credito';
    case CirculoDeCredito = 'circulo_de_credito';
    case Simulador = 'simulador';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
