<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Enums;

/** Canal por el que entró el pago (atribución y reportes). */
enum CanalPago: string
{
    case CajaSucursal = 'caja_sucursal';
    case Campo = 'campo';
    case Banco = 'banco';
    case Conciliacion = 'conciliacion';
    case App = 'app';
    case Nomina = 'nomina';

    /** El dinero entra a una sesión de caja (efectivo por persona). */
    public function usaCaja(): bool
    {
        return $this === self::CajaSucursal || $this === self::Campo;
    }
}
