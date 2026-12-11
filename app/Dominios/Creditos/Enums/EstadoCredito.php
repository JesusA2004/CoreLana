<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

/**
 * Máquina de estados del crédito:
 *
 *   pendiente_desembolso ─► vigente ⇄ vencido ─► liquidado | castigado | reestructurado
 *          └─► cancelado        └──────────────► liquidado | castigado | reestructurado
 *
 * Estados finales: liquidado, castigado, reestructurado, cancelado (el trigger creditos_proteger
 * impide salir de ellos; liquidado solo se reabre por el reverso del pago que lo liquidó).
 */
enum EstadoCredito: string
{
    case PendienteDesembolso = 'pendiente_desembolso';
    case Vigente = 'vigente';
    case Vencido = 'vencido';
    case Liquidado = 'liquidado';
    case Castigado = 'castigado';
    case Reestructurado = 'reestructurado';
    case Cancelado = 'cancelado';

    /** @return list<self> */
    public function transiciones(): array
    {
        return match ($this) {
            self::PendienteDesembolso => [self::Vigente, self::Cancelado],
            self::Vigente => [self::Vencido, self::Liquidado, self::Castigado, self::Reestructurado],
            self::Vencido => [self::Vigente, self::Liquidado, self::Castigado, self::Reestructurado],
            // Solo por el reverso del pago que lo liquidó (cheque devuelto, error de captura).
            self::Liquidado => [self::Vigente, self::Vencido],
            default => [],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->transiciones(), true);
    }

    /** Desembolsado y con saldo (admite pagos, devengos y cargos). */
    public function esActivo(): bool
    {
        return $this === self::Vigente || $this === self::Vencido;
    }

    public function esFinal(): bool
    {
        return $this->transiciones() === [] || $this === self::Liquidado;
    }

    /** @return list<string> */
    public static function activos(): array
    {
        return [self::Vigente->value, self::Vencido->value];
    }
}
