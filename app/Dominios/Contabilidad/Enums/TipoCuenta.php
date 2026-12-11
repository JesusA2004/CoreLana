<?php

namespace App\Dominios\Contabilidad\Enums;

enum TipoCuenta: string
{
    case Activo = 'activo';
    case Pasivo = 'pasivo';
    case Capital = 'capital';
    case Ingreso = 'ingreso';
    case Gasto = 'gasto';
    case Orden = 'orden';

    /**
     * Naturaleza habitual del tipo (las cuentas complementarias, p. ej. estimaciones
     * del activo, pueden tener la naturaleza contraria y se declaran explícitamente).
     */
    public function naturalezaHabitual(): NaturalezaCuenta
    {
        return match ($this) {
            self::Activo, self::Gasto, self::Orden => NaturalezaCuenta::Deudora,
            self::Pasivo, self::Capital, self::Ingreso => NaturalezaCuenta::Acreedora,
        };
    }

    public function esDeResultados(): bool
    {
        return $this === self::Ingreso || $this === self::Gasto;
    }
}
