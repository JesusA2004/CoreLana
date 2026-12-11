<?php

namespace App\Dominios\Tesoreria\Enums;

/**
 * Máquina de estados de fondeos y remesas.
 *
 *   solicitado → autorizado → enviado → recibido
 *   solicitado → rechazado | cancelado
 *   autorizado → rechazado | cancelado
 *
 * Con autorización dual la primera autorización NO cambia el estado (queda registrada en
 * primer_autorizador_id); la segunda, de otra persona, pasa a autorizado.
 */
enum EstadoTraslado: string
{
    case Solicitado = 'solicitado';
    case Autorizado = 'autorizado';
    case Enviado = 'enviado';
    case Recibido = 'recibido';
    case Rechazado = 'rechazado';
    case Cancelado = 'cancelado';

    /**
     * @return list<self>
     */
    public function siguientes(): array
    {
        return match ($this) {
            self::Solicitado => [self::Autorizado, self::Rechazado, self::Cancelado],
            self::Autorizado => [self::Enviado, self::Rechazado, self::Cancelado],
            self::Enviado => [self::Recibido],
            self::Recibido, self::Rechazado, self::Cancelado => [],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }

    public function esFinal(): bool
    {
        return $this->siguientes() === [];
    }
}
