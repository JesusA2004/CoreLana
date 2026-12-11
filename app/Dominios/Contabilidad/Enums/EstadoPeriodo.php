<?php

namespace App\Dominios\Contabilidad\Enums;

/**
 * Máquina de estados del periodo contable (reforzada también por el trigger
 * contabilidad_validar_periodo):
 *
 *   abierto ──iniciar cierre──> en_cierre ──cerrar──> cerrado
 *      ^                           │                    │
 *      └──── cancelar cierre ──────┘                    │
 *      └──────────── reabrir (autorizado y auditado) ───┘
 */
enum EstadoPeriodo: string
{
    case Abierto = 'abierto';
    case EnCierre = 'en_cierre';
    case Cerrado = 'cerrado';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Abierto => [self::EnCierre],
            self::EnCierre => [self::Abierto, self::Cerrado],
            self::Cerrado => [self::Abierto],
        };
    }

    public function puedeTransicionarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }

    /**
     * ¿Admite contabilizar una póliza del tipo indicado?
     */
    public function admitePolizas(TipoPoliza $tipo): bool
    {
        return match ($this) {
            self::Abierto => true,
            self::EnCierre => in_array($tipo, [TipoPoliza::Ajuste, TipoPoliza::Cierre], true),
            self::Cerrado => false,
        };
    }
}
