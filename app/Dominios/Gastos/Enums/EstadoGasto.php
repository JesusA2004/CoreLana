<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Enums;

/**
 * Máquina de estados del gasto (reforzada también por el trigger gastos_validar en PostgreSQL):
 *
 *   borrador → solicitado → autorizado → pagado → comprobado
 *   borrador → autorizado (total bajo el umbral de autorización de la categoría)
 *   solicitado → rechazado;  borrador|solicitado|autorizado → cancelado
 *   pagado|comprobado → reversado (contra-asiento + reverso/reintegro de caja)
 */
enum EstadoGasto: string
{
    case Borrador = 'borrador';
    case Solicitado = 'solicitado';
    case Autorizado = 'autorizado';
    case Pagado = 'pagado';
    case Comprobado = 'comprobado';
    case Rechazado = 'rechazado';
    case Cancelado = 'cancelado';
    case Reversado = 'reversado';

    /** @return list<self> */
    public function siguientes(): array
    {
        return match ($this) {
            self::Borrador => [self::Solicitado, self::Autorizado, self::Cancelado],
            self::Solicitado => [self::Autorizado, self::Rechazado, self::Cancelado],
            self::Autorizado => [self::Pagado, self::Cancelado],
            self::Pagado => [self::Comprobado, self::Reversado],
            self::Comprobado => [self::Reversado],
            self::Rechazado, self::Cancelado, self::Reversado => [],
        };
    }

    public function puedeIrA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }

    public function esDefinitivo(): bool
    {
        return $this->siguientes() === [];
    }

    /** El dinero ya salió (caja o banco) y no se ha revertido. */
    public function estaAplicado(): bool
    {
        return $this === self::Pagado || $this === self::Comprobado;
    }

    /** Se pueden adjuntar comprobantes. */
    public function admiteComprobantes(): bool
    {
        return in_array($this, [self::Borrador, self::Solicitado, self::Autorizado, self::Pagado], true);
    }

    /** Vocabulario de la exportación compatible Lendus (Pendiente, autorizado, aplicado, cancelado). */
    public function estatusLendus(): string
    {
        return match ($this) {
            self::Borrador, self::Solicitado => 'PENDIENTE',
            self::Autorizado => 'AUTORIZADO',
            self::Pagado, self::Comprobado => 'APLICADO',
            self::Rechazado, self::Cancelado, self::Reversado => 'CANCELADO',
        };
    }

    /** @return list<string> */
    public static function valoresAplicados(): array
    {
        return [self::Pagado->value, self::Comprobado->value];
    }
}
