<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

/**
 * Ganchos de arranque del dominio Seguridad.
 *
 * - Guard Sanctum: un token de un usuario bloqueado o dado de baja es inválido aunque exista
 *   (defensa en profundidad: la baja/bloqueo ya borra los tokens; EstablecerContextoEmpresa
 *   también lo rechaza). Falla cerrado.
 */
final class ProveedorSeguridad extends ServiceProvider
{
    public function boot(): void
    {
        Sanctum::authenticateAccessTokensUsing(static function (PersonalAccessToken $token, bool $valido): bool {
            if (! $valido) {
                return false;
            }

            $fila = DB::table('users')->where('id', $token->getAttribute('tokenable_id'))->first(['bloqueado_en', 'dado_de_baja_en']);

            return $fila !== null && $fila->bloqueado_en === null && $fila->dado_de_baja_en === null;
        });
    }
}
