<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

/**
 * pendiente_recepcion ──► recibida   (conteo de la coordinadora; cierra la sesión)
 *        └────────────► rechazada  (con motivo; la sesión sigue pendiente_entrega)
 */
enum EstadoEntregaEfectivo: string
{
    case PendienteRecepcion = 'pendiente_recepcion';
    case Recibida = 'recibida';
    case Rechazada = 'rechazada';
}
