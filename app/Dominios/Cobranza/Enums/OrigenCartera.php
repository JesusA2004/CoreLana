<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Enums;

/**
 * Por qué un crédito está en la cola de un gestor:
 *  - titular: asignación titular vigente (asignaciones_cartera) en una ruta que no tiene suspendida.
 *  - cobertura: ruta que cubre hoy como volante (solo si cobranza.cola.volante_ve_ruta_completa = true).
 *  - tarea: cuenta asignada temporalmente por el gerente (asignaciones_tarea_cobranza vigente).
 */
enum OrigenCartera: string
{
    case Titular = 'titular';
    case Cobertura = 'cobertura';
    case Tarea = 'tarea';
}
