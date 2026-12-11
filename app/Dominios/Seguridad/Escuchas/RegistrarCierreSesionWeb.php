<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Escuchas;

use App\Dominios\Seguridad\Servicios\ServicioSesiones;
use App\Models\User;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;

/**
 * Logout del guard web → la sesión queda «cerrada» (cierre_de_sesion) en el historial.
 */
final class RegistrarCierreSesionWeb
{
    public function __construct(private readonly ServicioSesiones $sesiones) {}

    public function handle(Logout $evento): void
    {
        if ($evento->guard !== 'web' || ! $evento->user instanceof User || ! app()->bound('request')) {
            return;
        }

        /** @var Request $solicitud */
        $solicitud = app('request');

        if (! $solicitud->hasSession()) {
            return;
        }

        $uuid = $solicitud->session()->get(ServicioSesiones::CLAVE_SESION);
        $this->sesiones->registrarCierreWeb($evento->user->id, is_string($uuid) ? $uuid : null);
    }
}
