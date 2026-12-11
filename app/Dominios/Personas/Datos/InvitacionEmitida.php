<?php

namespace App\Dominios\Personas\Datos;

use App\Dominios\Personas\Modelos\InvitacionRegistro;

/**
 * Resultado de emitir una invitación. El token en claro solo existe aquí (una vez).
 */
final readonly class InvitacionEmitida
{
    public function __construct(
        public InvitacionRegistro $invitacion,
        public string $token,
        public string $url,
        public string $qrSvg,
    ) {}
}
