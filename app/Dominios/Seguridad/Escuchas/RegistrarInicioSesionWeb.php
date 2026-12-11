<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Escuchas;

use App\Dominios\Seguridad\Servicios\ServicioSesiones;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;

/**
 * Login del guard web (Fortify, «recordarme») → registro en historial_sesiones y uuid en la sesión.
 */
final class RegistrarInicioSesionWeb
{
    public function __construct(private readonly ServicioSesiones $sesiones) {}

    public function handle(Login $evento): void
    {
        if ($evento->guard !== 'web' || ! $evento->user instanceof User || ! app()->bound('request')) {
            return;
        }

        /** @var Request $solicitud */
        $solicitud = app('request');

        if (! $solicitud->hasSession()) {
            return;
        }

        $this->sesiones->registrarInicioWeb($evento->user, $solicitud->session(), $solicitud);
    }
}
