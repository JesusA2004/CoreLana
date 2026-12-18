<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Escuchas;

use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Auth\Events\Validated;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;

/**
 * Pipeline de autenticación web (Fortify → SessionGuard::attempt): el evento Validated se emite
 * DESPUÉS de verificar la contraseña y ANTES de iniciar la sesión. Un usuario bloqueado o dado de
 * baja no inicia sesión (falla cerrado con error de validación; se audita el intento).
 */
final class DenegarAccesoUsuarioBloqueado
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function handle(Validated $evento): void
    {
        if (! $evento->user instanceof User) {
            return;
        }

        $fila = DB::table('users')->where('id', $evento->user->id)->first(['bloqueado_en', 'dado_de_baja_en']);

        if ($fila === null || ($fila->bloqueado_en === null && $fila->dado_de_baja_en === null)) {
            return;
        }

        $this->auditoria->registrar('seguridad.autenticacion.denegada', $evento->user, null, null, [
            'motivo' => $fila->dado_de_baja_en !== null ? 'usuario_dado_de_baja' : 'usuario_bloqueado', 'guard' => $evento->guard,
        ]);

        // Mismo mensaje que credenciales incorrectas: no se revela el estado de la cuenta.
        throw ValidationException::withMessages([Fortify::username() => [trans('auth.failed')]]);
    }
}
