<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Enums;

/**
 * Estado de una sesión de acceso (historial_sesiones).
 *
 * activa → cerrada (por su titular) | revocada (por administrador, baja, dispositivo o token eliminado)
 *        | expirada (vencimiento del token o inactividad de la sesión web). Los estados finales son terminales:
 * una sesión cerrada nunca vuelve (reactivar a un usuario no revive sesiones).
 */
enum EstadoSesion: string
{
    case Activa = 'activa';
    case Cerrada = 'cerrada';
    case Revocada = 'revocada';
    case Expirada = 'expirada';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return $this === self::Activa ? [self::Cerrada, self::Revocada, self::Expirada] : [];
    }

    public function puedeCambiarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }
}
