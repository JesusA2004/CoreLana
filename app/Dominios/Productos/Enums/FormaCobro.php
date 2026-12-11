<?php

namespace App\Dominios\Productos\Enums;

/**
 * Cómo se cobra un concepto: descontado del desembolso, financiado (suma al capital), prorrateado en cuotas o al ocurrir el evento.
 */
enum FormaCobro: string
{
    case DescontadoDesembolso = 'descontado_desembolso';
    case Financiado = 'financiado';
    case EnCuotas = 'en_cuotas';
    case AlEvento = 'al_evento';
}
