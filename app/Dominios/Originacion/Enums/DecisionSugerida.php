<?php

namespace App\Dominios\Originacion\Enums;

/**
 * Sugerencia del pre-scoring automático. NUNCA es una decisión: la aprobación siempre
 * la toma una persona (o comité) con facultades, y la sugerencia no la habilita.
 */
enum DecisionSugerida: string
{
    case Aprobar = 'aprobar';
    case Revisar = 'revisar';
    case Rechazar = 'rechazar';
}
