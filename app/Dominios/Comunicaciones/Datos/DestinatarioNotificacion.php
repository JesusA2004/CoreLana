<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Datos;

use App\Dominios\Comunicaciones\Enums\AppMovil;
use InvalidArgumentException;

/**
 * A quién va una notificación: un usuario de la plataforma (interno o cliente de la app)
 * o una persona (cliente) que puede no tener usuario. ServicioNotificaciones resuelve
 * el otro extremo (usuario cliente de la persona / persona del usuario).
 */
final readonly class DestinatarioNotificacion
{
    /**
     * @param  list<AppMovil>|null  $apps  Restringe las apps push (null = según tipo de usuario)
     */
    private function __construct(
        public ?int $usuarioId,
        public ?int $personaId,
        public ?array $apps = null,
    ) {
        if ($usuarioId === null && $personaId === null) {
            throw new InvalidArgumentException('El destinatario requiere usuario o persona.');
        }
    }

    /**
     * @param  list<AppMovil>|null  $apps
     */
    public static function usuario(int $usuarioId, ?array $apps = null): self
    {
        return new self($usuarioId, null, $apps);
    }

    public static function persona(int $personaId): self
    {
        return new self(null, $personaId);
    }

    public function clave(): string
    {
        return $this->usuarioId !== null ? 'u'.$this->usuarioId : 'p'.$this->personaId;
    }
}
