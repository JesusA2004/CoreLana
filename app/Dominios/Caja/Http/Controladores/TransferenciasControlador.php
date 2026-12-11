<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Enums\EstadoTransferenciaCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Http\Recursos\PresentadorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\TransferenciaCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioTransferenciasCaja;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Transferencias de efectivo entre cajas en dos fases (enviar → recibir | rechazar).
 */
final class TransferenciasControlador extends ControladorCaja
{
    public function enviar(Request $request, string $sesion, ServicioTransferenciasCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $datos = $request->validate([
            'caja_destino_uuid' => ['required', 'uuid'],
            'monto' => self::reglaMonto(),
            'concepto' => ['nullable', 'string', 'max:300'],
        ]);
        $usuario = $this->autorizar($request, Permisos::TRANSFERENCIA_ENVIAR, $modelo->caja, BigDecimal::of($datos['monto']));
        if ($modelo->caja->esBoveda()) {
            $this->autorizador->verificar($usuario, Permisos::BOVEDA_TRASPASAR, $modelo->caja->ambito(), BigDecimal::of($datos['monto']));
        }

        return $this->idempotente($request, 'caja.transferencia.enviar', ['sesion' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $datos) {
            $t = $servicio->enviar($modelo->uuid, $datos['caja_destino_uuid'], BigDecimal::of($datos['monto']), $usuario, $datos['concepto'] ?? null);

            return [PresentadorCaja::transferencia($t), $t];
        });
    }

    public function recibir(Request $request, string $transferencia, ServicioTransferenciasCaja $servicio): JsonResponse
    {
        $t = $this->buscar($transferencia);
        $usuario = $this->autorizar($request, Permisos::TRANSFERENCIA_RECIBIR, Caja::query()->findOrFail($t->caja_destino_id));

        return $this->idempotente($request, 'caja.transferencia.recibir', ['transferencia' => $t->uuid], function () use ($servicio, $t, $usuario) {
            $resultado = $servicio->recibir($t->uuid, $usuario);

            return [PresentadorCaja::transferencia($resultado), $resultado];
        }, 200);
    }

    public function rechazar(Request $request, string $transferencia, ServicioTransferenciasCaja $servicio): JsonResponse
    {
        $t = $this->buscar($transferencia);
        $usuario = $this->autorizar($request, Permisos::TRANSFERENCIA_RECHAZAR, Caja::query()->findOrFail($t->caja_destino_id));
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);

        return $this->idempotente($request, 'caja.transferencia.rechazar', ['transferencia' => $t->uuid] + $datos, function () use ($servicio, $t, $usuario, $datos) {
            $resultado = $servicio->rechazar($t->uuid, $usuario, $datos['motivo']);

            return [PresentadorCaja::transferencia($resultado), $resultado];
        }, 200);
    }

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'caja_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoTransferenciaCaja::class)],
        ]);
        $caja = isset($filtros['caja_uuid']) ? $this->buscarCaja($filtros['caja_uuid']) : null;
        $this->autorizar($request, Permisos::TRANSFERENCIA_VER, $caja);

        $lista = TransferenciaCaja::query()
            ->when($caja !== null, fn ($q) => $q->where(fn ($w) => $w->where('caja_origen_id', $caja?->id)->orWhere('caja_destino_id', $caja?->id)))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (TransferenciaCaja $t) => PresentadorCaja::transferencia($t))->all()]);
    }

    public function show(Request $request, string $transferencia): JsonResponse
    {
        $t = $this->buscar($transferencia);
        $this->autorizar($request, Permisos::TRANSFERENCIA_VER, Caja::query()->findOrFail($t->caja_origen_id));

        return response()->json(['data' => PresentadorCaja::transferencia($t)]);
    }

    private function buscar(string $uuid): TransferenciaCaja
    {
        return TransferenciaCaja::query()->where('uuid', $uuid)->first()
            ?? throw new ErrorCaja('transferencia_no_encontrada', 'Transferencia no encontrada.', null, 404);
    }
}
