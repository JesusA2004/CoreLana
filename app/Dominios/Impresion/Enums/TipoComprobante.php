<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Enums;

/** Comprobantes de campo que se imprimen con plantilla (ADR 0007). */
enum TipoComprobante: string
{
    case Pago = 'pago';
    case Desembolso = 'desembolso';
    case EntregaEfectivo = 'entrega_efectivo';
    case PromesaPago = 'promesa_pago';
    case Convenio = 'convenio';
    case Visita = 'visita';
    case Reimpresion = 'reimpresion';
}
