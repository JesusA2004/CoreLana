<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Enums;

/**
 * Máquina de estados del grupo solidario:
 *
 *   formacion ──► activo ⇄ suspendido
 *       │           │          │
 *       └───────────┴──────────┴──► disuelto (terminal)
 *
 * Solo `activo` puede iniciar ciclos (créditos). `formacion` y `activo` admiten altas de integrantes.
 */
enum EstadoGrupo: string
{
    case Formacion = 'formacion';
    case Activo = 'activo';
    case Suspendido = 'suspendido';
    case Disuelto = 'disuelto';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Formacion => [self::Activo, self::Disuelto],
            self::Activo => [self::Suspendido, self::Disuelto],
            self::Suspendido => [self::Activo, self::Disuelto],
            self::Disuelto => [],
        };
    }

    public function puedeCambiarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }

    public function admiteAltas(): bool
    {
        return $this === self::Formacion || $this === self::Activo;
    }
}
