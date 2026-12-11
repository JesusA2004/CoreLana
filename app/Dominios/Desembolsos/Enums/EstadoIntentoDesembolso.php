<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Enums;

/** Estado de un envío al banco (SPEI, layout o documento). Solo se resuelve una vez (trigger). */
enum EstadoIntentoDesembolso: string
{
    case Enviado = 'enviado';
    case PendienteConfirmacion = 'pendiente_confirmacion';
    case Exitoso = 'exitoso';
    case Rechazado = 'rechazado';
    case Error = 'error';

    public function vivo(): bool
    {
        return $this === self::Enviado || $this === self::PendienteConfirmacion;
    }
}
