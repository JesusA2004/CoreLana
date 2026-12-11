<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Enums\EstadoDiferenciaCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Http\Recursos\PresentadorCaja;
use App\Dominios\Caja\Modelos\ArqueoCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\DiferenciaCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioDiferenciasCaja;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Diferencias de caja: registro desde arqueo, justificación y autorización (+ contabilización).
 */
final class DiferenciasControlador extends ControladorCaja
{
    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'caja_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoDiferenciaCaja::class)],
        ]);
        $caja = isset($filtros['caja_uuid']) ? $this->buscarCaja($filtros['caja_uuid']) : null;
        $this->autorizar($request, Permisos::DIFERENCIA_VER, $caja);

        $lista = DiferenciaCaja::query()
            ->when($caja !== null, fn ($q) => $q->where('caja_id', $caja?->id))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (DiferenciaCaja $d) => PresentadorCaja::diferencia($d))->all()]);
    }

    public function registrar(Request $request, string $sesion, ServicioDiferenciasCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $usuario = $this->autorizar($request, Permisos::DIFERENCIA_REGISTRAR, $modelo->caja);
        $datos = $request->validate(['arqueo_uuid' => ['required', 'uuid']]);
        $arqueo = ArqueoCaja::query()->where('uuid', $datos['arqueo_uuid'])->where('sesion_id', $modelo->id)->first()
            ?? throw new ErrorCaja('arqueo_no_encontrado', 'Arqueo no encontrado en la sesión.', null, 404);

        return $this->idempotente($request, 'caja.diferencia.registrar', ['sesion' => $modelo->uuid] + $datos, function () use ($servicio, $arqueo, $usuario) {
            $d = $servicio->registrarDesdeArqueo($arqueo->uuid, $usuario);

            return [PresentadorCaja::diferencia($d), $d];
        });
    }

    public function justificar(Request $request, string $diferencia, ServicioDiferenciasCaja $servicio): JsonResponse
    {
        $d = $this->buscar($diferencia);
        $usuario = $this->autorizar($request, Permisos::DIFERENCIA_JUSTIFICAR, Caja::query()->findOrFail($d->caja_id));
        $datos = $request->validate(['justificacion' => ['required', 'string', 'min:10', 'max:2000']]);

        return response()->json(['data' => PresentadorCaja::diferencia($servicio->justificar($d->uuid, $usuario, $datos['justificacion']))]);
    }

    /** La autoriza el SUPERVISOR autenticado (nunca el cajero responsable); contabiliza caja.diferencia. */
    public function autorizarDiferencia(Request $request, string $diferencia, ServicioDiferenciasCaja $servicio): JsonResponse
    {
        $d = $this->buscar($diferencia);
        $caja = Caja::query()->findOrFail($d->caja_id);
        $usuario = $this->autorizar($request, Permisos::DIFERENCIA_AUTORIZAR, $caja, $d->monto);
        $datos = $request->validate(['comentario' => ['nullable', 'string', 'max:1000']]);

        return $this->idempotente($request, 'caja.diferencia.autorizar', ['diferencia' => $d->uuid] + $datos, function () use ($servicio, $d, $usuario, $datos) {
            $resultado = $servicio->autorizar($d->uuid, $usuario, $datos['comentario'] ?? null);

            return [PresentadorCaja::diferencia($resultado), $resultado];
        }, 200);
    }

    private function buscar(string $uuid): DiferenciaCaja
    {
        return DiferenciaCaja::query()->where('uuid', $uuid)->first()
            ?? throw new ErrorCaja('diferencia_no_encontrada', 'Diferencia no encontrada.', null, 404);
    }
}
