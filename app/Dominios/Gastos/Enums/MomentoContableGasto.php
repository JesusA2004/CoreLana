<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Enums;

/**
 * Cuándo se reconoce el gasto en contabilidad (configuración de empresa `gastos.momento_contable`):
 *  - pago (por omisión): el reconocimiento (cargo gasto + IVA acreditable) se contabiliza al pagar.
 *  - comprobacion: devengo; al pagar solo se registra la salida de dinero contra el acreedor puente
 *    y el reconocimiento se contabiliza al comprobar.
 */
enum MomentoContableGasto: string
{
    case Pago = 'pago';
    case Comprobacion = 'comprobacion';
}
