<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Enums;

/**
 * Máquina de estados del pago (reforzada por el trigger pagos_proteger):
 *
 *   registrado ──► aplicado | aplicado_con_observacion | en_revision
 *   en_revision ──► aplicado | aplicado_con_observacion        (resolución del supervisor)
 *   aplicado | aplicado_con_observacion ──► reversado           (reverso autorizado)
 *
 * ADR 0006: un pago recibido nunca se rechaza ni se descarta; lo que no se puede aplicar queda
 * en_revision con alerta.
 */
enum EstadoPago: string
{
    case Registrado = 'registrado';
    case Aplicado = 'aplicado';
    case AplicadoConObservacion = 'aplicado_con_observacion';
    case EnRevision = 'en_revision';
    case Reversado = 'reversado';

    /** @return list<self> */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Registrado => [self::Aplicado, self::AplicadoConObservacion, self::EnRevision],
            self::EnRevision => [self::Aplicado, self::AplicadoConObservacion],
            self::Aplicado, self::AplicadoConObservacion => [self::Reversado],
            self::Reversado => [],
        };
    }

    public function puedeCambiarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }

    public function estaAplicado(): bool
    {
        return $this === self::Aplicado || $this === self::AplicadoConObservacion;
    }

    public function etiquetaLendus(): string
    {
        return match ($this) {
            self::Aplicado, self::AplicadoConObservacion => 'APLICADO',
            self::Reversado => 'REVERSADO',
            self::EnRevision => 'EN REVISION',
            self::Registrado => 'REGISTRADO',
        };
    }

    /** @return list<string> */
    public static function valoresAplicados(): array
    {
        return [self::Aplicado->value, self::AplicadoConObservacion->value];
    }
}
