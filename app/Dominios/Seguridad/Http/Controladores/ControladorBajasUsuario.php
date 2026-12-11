<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Seguridad\Acciones\DarDeBajaUsuario;
use App\Dominios\Seguridad\Acciones\ReactivarUsuario;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /seguridad/usuarios/{usuario}/baja      (seguridad.usuario.dar_de_baja)
 * POST /seguridad/usuarios/{usuario}/reactivar (seguridad.usuario.reactivar)
 */
final class ControladorBajasUsuario
{
    public function __construct(private readonly ServicioTitulares $titulares) {}

    public function baja(Request $request, string $usuario, DarDeBajaUsuario $accion): JsonResponse
    {
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:300']]);
        $titular = $this->titulares->resolver($usuario);

        $resultado = $accion->ejecutar($titular, $datos['motivo'], self::usuario($request));

        return new JsonResponse(['data' => ['usuario_uuid' => $titular->uuid, ...$resultado]]);
    }

    public function reactivar(Request $request, string $usuario, ReactivarUsuario $accion): JsonResponse
    {
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:300']]);
        $titular = $this->titulares->resolver($usuario);

        $estabaDeBaja = $accion->ejecutar($titular, $datos['motivo'], self::usuario($request));

        return new JsonResponse(['data' => ['usuario_uuid' => $titular->uuid, 'estaba_dado_de_baja' => $estabaDeBaja]]);
    }

    private static function usuario(Request $request): User
    {
        /** @var User $usuario */
        $usuario = $request->user();

        return $usuario;
    }
}
