<?php

namespace App\Dominios\Productos\Enums;

/**
 * Intereses exigibles en una liquidación anticipada.
 */
enum LiquidacionIntereses: string
{
    case DevengadosALaFecha = 'devengados_a_la_fecha';
    case PeriodoCompleto = 'periodo_completo';
}
