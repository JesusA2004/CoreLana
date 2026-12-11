<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Enums;

enum CanalNotificacion: string
{
    case Push = 'push';
    case Email = 'email';
    case Sms = 'sms';
    case InApp = 'in_app';

    /** Canales que requieren un usuario de la plataforma como destinatario. */
    public function requiereUsuario(): bool
    {
        return $this === self::Push || $this === self::InApp;
    }

    /** Canales que se difieren durante el horario de silencio (la bandeja nunca molesta). */
    public function interrumpe(): bool
    {
        return $this !== self::InApp;
    }

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
