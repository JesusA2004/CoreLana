<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum TipoComprobanteCaja: string
{
    case Apertura = 'apertura';
    case Arqueo = 'arqueo';
    case CorteParcial = 'corte_parcial';
    case Cierre = 'cierre';
    case TransferenciaEnvio = 'transferencia_envio';
    case TransferenciaRecepcion = 'transferencia_recepcion';
    case TransferenciaRechazo = 'transferencia_rechazo';
    case EntregaEfectivo = 'entrega_efectivo';
    case RecepcionEntrega = 'recepcion_entrega';
}
