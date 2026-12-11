<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Personas\Modelos\Contacto;
use Illuminate\Support\Facades\DB;

/**
 * Destinos de correo/teléfono: contactos vigentes de la persona (Personas, cifrados) y,
 * para correo, el correo del usuario como respaldo. Solo se descifran al enviar.
 */
final class DirectorioContactos
{
    public function correo(?int $personaId, ?int $usuarioId): ?string
    {
        if ($personaId !== null) {
            $contacto = Contacto::query()->where('persona_id', $personaId)->where('tipo', 'correo')->where('vigente', true)
                ->orderByDesc('principal')->orderByDesc('id')->first();
            $valor = $contacto?->valor_cifrado;
            if (is_string($valor) && filter_var($valor, FILTER_VALIDATE_EMAIL) !== false) {
                return $valor;
            }
        }

        if ($usuarioId !== null) {
            $correo = DB::table('users')->where('id', $usuarioId)->value('email');

            return is_string($correo) && filter_var($correo, FILTER_VALIDATE_EMAIL) !== false ? $correo : null;
        }

        return null;
    }

    public function telefono(?int $personaId): ?string
    {
        if ($personaId === null) {
            return null;
        }

        $contacto = Contacto::query()->where('persona_id', $personaId)->whereIn('tipo', ['celular', 'whatsapp'])->where('vigente', true)
            ->orderByDesc('principal')->orderByDesc('id')->first();

        return $contacto?->valor_cifrado;
    }
}
