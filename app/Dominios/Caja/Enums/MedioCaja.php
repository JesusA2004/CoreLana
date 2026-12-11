<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

/**
 * Medio del movimiento. Solo `efectivo` afecta el saldo de efectivo de la caja; los demás se
 * registran para el corte (totales por medio) y la conciliación con su dominio dueño.
 */
enum MedioCaja: string
{
    case Efectivo = 'efectivo';
    case Tarjeta = 'tarjeta';
    case Transferencia = 'transferencia';
    case Cheque = 'cheque';
    case Deposito = 'deposito';
    case Vale = 'vale';
    case Otro = 'otro';

    public function esEfectivo(): bool
    {
        return $this === self::Efectivo;
    }
}
