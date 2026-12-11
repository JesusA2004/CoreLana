<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Enums\RolAsignacionCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Http\Recursos\PresentadorCaja;
use App\Dominios\Caja\Modelos\AsignacionCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioAsignacionesCaja;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Responsables de caja: encargado (uno vigente) y suplentes. El historial nunca se sobrescribe;
 * el encargado solo cambia con la caja cerrada.
 */
final class AsignacionesControlador extends ControladorCaja
{
    public function index(Request $request, string $caja): JsonResponse
    {
        $modelo = $this->buscarCaja($caja);
        $this->autorizar($request, Permisos::ASIGNACION_VER, $modelo);
        $lista = AsignacionCaja::query()->where('caja_id', $modelo->id)->orderByDesc('id')->get();

        return response()->json(['data' => $lista->map(fn (AsignacionCaja $a) => PresentadorCaja::asignacion($a))->all()]);
    }

    public function store(Request $request, string $caja, ServicioAsignacionesCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarCaja($caja);
        $usuario = $this->autorizar($request, Permisos::ASIGNACION_GESTIONAR, $modelo);
        $datos = $request->validate([
            'usuario_uuid' => ['required', 'uuid'],
            'rol' => ['required', Rule::enum(RolAsignacionCaja::class)],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $asignado = $this->buscarUsuario($datos['usuario_uuid']);
        $asignacion = $servicio->asignar($modelo->uuid, $asignado, RolAsignacionCaja::from($datos['rol']), $usuario, $datos['motivo']);

        return response()->json(['data' => PresentadorCaja::asignacion($asignacion)], 201);
    }

    public function finalizar(Request $request, string $asignacion, ServicioAsignacionesCaja $servicio): JsonResponse
    {
        $modelo = AsignacionCaja::query()->where('uuid', $asignacion)->first()
            ?? throw new ErrorCaja('asignacion_no_encontrada', 'Asignación no encontrada.', null, 404);
        $usuario = $this->autorizar($request, Permisos::ASIGNACION_GESTIONAR, Caja::query()->findOrFail($modelo->caja_id));
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);

        return response()->json(['data' => PresentadorCaja::asignacion($servicio->finalizar($modelo->uuid, $usuario, $datos['motivo']))]);
    }

    /** Caja operativa propia del usuario autenticado (o null si no maneja efectivo). */
    public function mia(Request $request, ServicioAsignacionesCaja $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CAJA_VER);
        $caja = $servicio->cajaOperativaDe($usuario);

        return response()->json(['data' => $caja !== null ? PresentadorCaja::caja($caja) : null]);
    }
}
