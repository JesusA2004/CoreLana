<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Enums;

/** Estado de una entrega de efectivo capturada en campo (ADR 0006: recibida → aplicada | aplicada_con_observacion | en_revision). */
enum EstadoRecepcionCampo: string
{
    case Recibida = 'recibida';
    case Aplicada = 'aplicada';
    case AplicadaConObservacion = 'aplicada_con_observacion';
    case EnRevision = 'en_revision';

    public function aplicada(): bool
    {
        return $this === self::Aplicada || $this === self::AplicadaConObservacion;
    }
}
