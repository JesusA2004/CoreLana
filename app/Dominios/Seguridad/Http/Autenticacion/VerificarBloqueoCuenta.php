<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Autenticacion;

use App\Dominios\Seguridad\Servicios\GuardiaInicioSesion;
use Closure;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;

/**
 * Paso del pipeline de inicio de sesión web (Fortify::authenticateThrough): una cuenta en bloqueo
 * temporal recibe la espera de inmediato, sin consultar usuarios ni calcular hashes.
 */
final class VerificarBloqueoCuenta
{
    public function __construct(private readonly GuardiaInicioSesion $guardia) {}

    public function handle(Request $solicitud, Closure $siguiente): mixed
    {
        $correo = $solicitud->input(Fortify::username());
        $segundos = is_string($correo) ? $this->guardia->segundosDeBloqueo($correo) : 0;

        if ($segundos > 0) {
            return GuardiaInicioSesion::respuestaEsperaWeb($solicitud, $segundos, Fortify::username());
        }

        return $siguiente($solicitud);
    }
}
