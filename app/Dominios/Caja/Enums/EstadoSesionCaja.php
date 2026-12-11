<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

/**
 * Máquina de estados de la sesión de caja:
 *
 *   abierta ──► en_corte ──► pendiente_entrega ──► cerrada
 *      │  ▲         │                                 ▲
 *      │  └─────────┘ (reanudar)  └───────────────────┘ (sin efectivo que entregar)
 *      └──► cancelada  (solo sin movimientos operativos)
 *
 * Solo `abierta` admite movimientos operativos; en `en_corte` solo el ajuste de cierre; en
 * `pendiente_entrega` solo la entrega a la coordinadora (y el ajuste por su conteo). Una sesión
 * cerrada o cancelada no vuelve a abrirse (trigger caja_validar_cierre_sesion).
 */
enum EstadoSesionCaja: string
{
    case Abierta = 'abierta';
    case EnCorte = 'en_corte';
    case PendienteEntrega = 'pendiente_entrega';
    case Cerrada = 'cerrada';
    case Cancelada = 'cancelada';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Abierta => [self::EnCorte, self::Cancelada],
            self::EnCorte => [self::Abierta, self::PendienteEntrega, self::Cerrada],
            self::PendienteEntrega => [self::Cerrada],
            self::Cerrada, self::Cancelada => [],
        };
    }

    public function puedeCambiarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }

    /** Ocupa la caja (ciclo abierto): impide otra apertura. */
    public function esViva(): bool
    {
        return in_array($this, [self::Abierta, self::EnCorte, self::PendienteEntrega], true);
    }

    /** Admite conteos (arqueo/cierre). */
    public function admiteConteo(): bool
    {
        return $this === self::Abierta || $this === self::EnCorte;
    }

    /**
     * @return list<string>
     */
    public static function valoresVivos(): array
    {
        return [self::Abierta->value, self::EnCorte->value, self::PendienteEntrega->value];
    }
}
