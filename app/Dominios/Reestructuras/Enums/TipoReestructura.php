<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Enums;

use App\Dominios\Personas\Enums\OperacionBloqueo;
use App\Dominios\Reestructuras\Permisos;

/**
 * Tipo de solicitud de reestructura:
 *  - reestructura:      mismo crédito, nueva versión de condiciones y calendario.
 *  - renovacion:        crédito nuevo que liquida el anterior (puede incluir dinero nuevo).
 *  - refinanciamiento:  crédito nuevo que liquida el anterior en condiciones distintas.
 *  - unificacion:       varios créditos de la misma persona → un crédito nuevo (relaciones N:1).
 *  - condonacion:       quita / condonación parcial (ServicioCredito::condonar, clase CONDONACION).
 *  - castigo:           write-off a cuentas de orden; el crédito sigue en cobranza (recuperación).
 */
enum TipoReestructura: string
{
    case Reestructura = 'reestructura';
    case Renovacion = 'renovacion';
    case Refinanciamiento = 'refinanciamiento';
    case Unificacion = 'unificacion';
    case Condonacion = 'condonacion';
    case Castigo = 'castigo';

    /** Genera un crédito nuevo por Originación/Créditos y la liquidación la ejecuta Desembolsos. */
    public function creaCreditoNuevo(): bool
    {
        return in_array($this, [self::Renovacion, self::Refinanciamiento, self::Unificacion], true);
    }

    public function permisoSolicitar(): string
    {
        return 'reestructuras.'.$this->value.'.solicitar';
    }

    public function permisoAutorizar(): string
    {
        return 'reestructuras.'.$this->value.'.autorizar';
    }

    /** Operación de bloqueo de personas que aplica (null = no se verifica, p. ej. medidas de cobranza). */
    public function operacionBloqueo(): ?string
    {
        return match ($this) {
            self::Reestructura => OperacionBloqueo::Reestructura->value,
            self::Renovacion, self::Refinanciamiento, self::Unificacion => OperacionBloqueo::Renovacion->value,
            default => null,
        };
    }

    /** Relación entre créditos que produce (null = ninguna). */
    public function tipoRelacion(): ?string
    {
        return match ($this) {
            self::Reestructura, self::Renovacion, self::Refinanciamiento, self::Unificacion => $this->value,
            default => null,
        };
    }

    public function minimoCreditos(): int
    {
        return $this === self::Unificacion ? 2 : 1;
    }

    public function maximoCreditos(): int
    {
        return $this === self::Unificacion ? 10 : 1;
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }

    /** @return list<string> */
    public static function permisosSolicitar(): array
    {
        return array_map(fn (self $t) => $t->permisoSolicitar(), self::cases());
    }

    public function etiqueta(): string
    {
        return match ($this) {
            self::Reestructura => 'Reestructura',
            self::Renovacion => 'Renovación',
            self::Refinanciamiento => 'Refinanciamiento',
            self::Unificacion => 'Unificación',
            self::Condonacion => 'Condonación (quita)',
            self::Castigo => 'Castigo',
        };
    }

    public static function permisoGeneral(): string
    {
        return Permisos::SOLICITUD_VER;
    }
}
