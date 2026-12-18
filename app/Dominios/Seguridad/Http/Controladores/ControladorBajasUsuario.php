<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Creditos\Servicios\ServicioCartera;
use App\Dominios\Seguridad\Acciones\DarDeBajaUsuario;
use App\Dominios\Seguridad\Acciones\ReactivarUsuario;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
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
    public function __construct(
        private readonly ServicioTitulares $titulares,
        private readonly ServicioCartera $cartera,
    ) {}

    public function baja(Request $request, string $usuario, DarDeBajaUsuario $accion): JsonResponse
    {
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:3', 'max:300'],
            // La baja exige traspasar antes la cartera; con true procede y la cartera queda pendiente de traspaso.
            'dejar_cartera_pendiente' => ['sometimes', 'boolean'],
        ]);
        $titular = $this->titulares->resolver($usuario);

        $cartera = $this->cartera->creditosAsignadosA($titular->id);
        if ($cartera > 0 && ! ($datos['dejar_cartera_pendiente'] ?? false)) {
            throw new ExcepcionApi(409, 'seguridad.cartera_pendiente_de_traspaso',
                "Esta persona todavía tiene {$cartera} ".($cartera === 1 ? 'crédito asignado' : 'créditos asignados').'. Antes de darla de baja, traspasa su cartera a otro gestor. '
                .'Si necesitas darla de baja ya, confirma que su cartera quede pendiente de traspaso.',
                ['creditos_asignados' => $cartera, 'campo_confirmacion' => 'dejar_cartera_pendiente']);
        }

        $resultado = $accion->ejecutar($titular, $datos['motivo'], self::usuario($request));
        $resultado['cartera_pendiente_de_traspaso'] = $cartera;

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
