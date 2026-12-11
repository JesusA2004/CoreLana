<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

/**
 * Estado derivado de una cuota (lo recalcula el libro): pendiente (sin pagos, no vencida),
 * parcial (con pagos y saldo, no vencida), vencida (saldo y fecha_vencimiento < fecha de referencia),
 * pagada (saldo 0 con pagos), condonada (saldo 0 por condonación), reemplazada (calendario posterior).
 */
enum EstadoCuota: string
{
    case Pendiente = 'pendiente';
    case Parcial = 'parcial';
    case Pagada = 'pagada';
    case Vencida = 'vencida';
    case Condonada = 'condonada';
    case Reemplazada = 'reemplazada';
}
