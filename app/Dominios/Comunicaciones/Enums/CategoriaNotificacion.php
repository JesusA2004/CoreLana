<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Enums;

use App\Dominios\Personas\Enums\TipoConsentimiento;

/**
 * Categoría de negocio de una notificación. Define si el usuario puede desactivarla,
 * qué consentimiento de Personas exige a un cliente y si respeta el horario de silencio.
 */
enum CategoriaNotificacion: string
{
    case Seguridad = 'seguridad';
    case Transaccional = 'transaccional';
    case RecordatorioPago = 'recordatorio_pago';
    case AlertaOperativa = 'alerta_operativa';
    case Cuenta = 'cuenta';
    case Comercial = 'comercial';

    /** Obligatorias: seguridad y comprobantes de operaciones (recibos). No se pueden desactivar. */
    public function esObligatoria(): bool
    {
        return $this === self::Seguridad || $this === self::Transaccional;
    }

    /** Consentimiento (dominio Personas) que debe estar vigente para enviar a la persona. */
    public function consentimientoRequerido(): ?TipoConsentimiento
    {
        return match ($this) {
            self::RecordatorioPago => TipoConsentimiento::Comunicaciones,
            self::Comercial => TipoConsentimiento::ComunicacionesComerciales,
            default => null,
        };
    }

    /** Las alertas de seguridad y operativas (en jornada) no esperan al fin del silencio. */
    public function respetaSilencio(): bool
    {
        return ! in_array($this, [self::Seguridad, self::AlertaOperativa], true);
    }

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
