<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Conceptos financieros que componen una cuota o un saldo. El orden de prelación
 * de aplicación de pagos se configura por versión de producto usando estos códigos.
 */
enum TipoConcepto: string
{
    case Capital = 'capital';
    case InteresOrdinario = 'interes_ordinario';
    case IvaInteresOrdinario = 'iva_interes_ordinario';
    case InteresMoratorio = 'interes_moratorio';
    case IvaInteresMoratorio = 'iva_interes_moratorio';
    case Comision = 'comision';
    case IvaComision = 'iva_comision';
    case Seguro = 'seguro';
    case CargoInicial = 'cargo_inicial';
    case CargoAdicional = 'cargo_adicional';
    case IvaCargo = 'iva_cargo';
}
