<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Enums\EstadoEntregaEfectivo;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Http\Recursos\PresentadorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\ComprobanteCaja;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioComprobantesCaja;
use App\Dominios\Caja\Servicios\ServicioEntregasEfectivo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Entregas de efectivo de cierre a la coordinadora: registro (tras un rechazo), recepción con
 * conteo propio, rechazo con motivo, destino del resguardo (depósito / traslado), bandeja de
 * pendientes, comprobante PDF y exportación CSV.
 */
final class EntregasControlador extends ControladorCaja
{
    /** Bandeja: por omisión las pendientes de recepción dirigidas al usuario (coordinadora). */
    public function index(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::ENTREGA_VER);
        $filtros = $request->validate([
            'estado' => ['nullable', 'in:pendiente_recepcion,recibida,rechazada'],
            'todas' => ['nullable', 'boolean'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $consulta = EntregaEfectivo::query()->orderByDesc('id')
            ->where('estado', $filtros['estado'] ?? EstadoEntregaEfectivo::PendienteRecepcion->value);
        if (! ($filtros['todas'] ?? false)) {
            $consulta->where(fn ($q) => $q->where('recibido_por', $usuario->id)->orWhere('entregado_por', $usuario->id));
        }
        $pagina = $consulta->paginate((int) ($filtros['por_pagina'] ?? 50));
        $visibles = collect($pagina->items())->filter(fn (EntregaEfectivo $e) => $e->recibido_por === $usuario->id || $e->entregado_por === $usuario->id
            || $this->autorizador->puede($usuario, Permisos::ENTREGA_VER, Caja::query()->findOrFail($e->caja_id)->ambito()));

        return response()->json([
            'data' => $visibles->map(fn (EntregaEfectivo $e) => PresentadorCaja::entrega($e))->values()->all(),
            'meta' => ['pagina' => $pagina->currentPage(), 'total' => $pagina->total()],
        ]);
    }

    public function show(Request $request, string $entrega): JsonResponse
    {
        $modelo = $this->buscar($entrega);
        $this->autorizar($request, Permisos::ENTREGA_VER, Caja::query()->findOrFail($modelo->caja_id));

        return response()->json(['data' => PresentadorCaja::entrega($modelo)]);
    }

    /** Nueva entrega de una sesión pendiente_entrega cuya entrega anterior fue rechazada. */
    public function registrar(Request $request, string $sesion, ServicioEntregasEfectivo $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $usuario = $this->autorizar($request, Permisos::ENTREGA_REGISTRAR, $modelo->caja);
        $datos = $request->validate(['coordinadora_uuid' => ['required', 'uuid']] + self::reglasConteo('conteo', false));
        $coordinadora = $this->buscarUsuario($datos['coordinadora_uuid'], 'coordinadora_uuid');
        $conteo = isset($datos['conteo']) ? SesionesControlador::conteo($datos['conteo']) : null;

        return $this->idempotente($request, 'caja.entrega.registrar', ['sesion' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $coordinadora, $conteo) {
            $entrega = $servicio->registrar($modelo->uuid, $usuario, $coordinadora, $conteo);

            return [PresentadorCaja::entrega($entrega), $entrega];
        });
    }

    public function recibir(Request $request, string $entrega, ServicioEntregasEfectivo $servicio): JsonResponse
    {
        $modelo = $this->buscar($entrega);
        $usuario = $this->autorizar($request, Permisos::ENTREGA_RECIBIR, Caja::query()->findOrFail($modelo->caja_id), $modelo->monto);
        $datos = $request->validate(self::reglasConteo() + ['caja_resguardo_uuid' => ['nullable', 'uuid']]);
        $conteo = SesionesControlador::conteo($datos['conteo']);

        return $this->idempotente($request, 'caja.entrega.recibir', ['entrega' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $conteo, $datos) {
            $resultado = $servicio->recibir($modelo->uuid, $usuario, $conteo, $datos['caja_resguardo_uuid'] ?? null);

            return [PresentadorCaja::entrega($resultado), $resultado];
        }, 200);
    }

    public function rechazar(Request $request, string $entrega, ServicioEntregasEfectivo $servicio): JsonResponse
    {
        $modelo = $this->buscar($entrega);
        $usuario = $this->autorizar($request, Permisos::ENTREGA_RECHAZAR, Caja::query()->findOrFail($modelo->caja_id));
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);

        return $this->idempotente($request, 'caja.entrega.rechazar', ['entrega' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $datos) {
            $resultado = $servicio->rechazar($modelo->uuid, $usuario, $datos['motivo']);

            return [PresentadorCaja::entrega($resultado), $resultado];
        }, 200);
    }

    public function depositar(Request $request, string $entrega, ServicioEntregasEfectivo $servicio): JsonResponse
    {
        $modelo = $this->buscar($entrega);
        $usuario = $this->usuario($request);
        $datos = $request->validate([
            'cuenta_contrapartida' => ['required', 'string', 'max:30'],
            'cuenta_bancaria_uuid' => ['required', 'uuid'],
            'referencia' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->idempotente($request, 'caja.resguardo.depositar', ['entrega' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $datos) {
            $resultado = $servicio->depositar($modelo->uuid, $usuario, $datos['cuenta_contrapartida'], $datos['cuenta_bancaria_uuid'], array_filter(['referencia' => $datos['referencia'] ?? null]));

            return [PresentadorCaja::entrega($resultado), $resultado];
        }, 200);
    }

    public function trasladar(Request $request, string $entrega, ServicioEntregasEfectivo $servicio): JsonResponse
    {
        $modelo = $this->buscar($entrega);
        $usuario = $this->usuario($request);
        $datos = $request->validate(['caja_destino_uuid' => ['required', 'uuid']]);

        return $this->idempotente($request, 'caja.resguardo.trasladar', ['entrega' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $datos) {
            $resultado = $servicio->trasladar($modelo->uuid, $usuario, $datos['caja_destino_uuid']);

            return [PresentadorCaja::entrega($resultado), $resultado];
        }, 200);
    }

    /** Comprobante PDF de la entrega (firmas entregó / recibió, monto y desglose). */
    public function pdf(Request $request, string $entrega, ServicioComprobantesCaja $comprobantes): Response
    {
        $modelo = $this->buscar($entrega);
        $this->autorizar($request, Permisos::ENTREGA_VER, Caja::query()->findOrFail($modelo->caja_id));
        $comprobante = ComprobanteCaja::query()->where('documento_tipo', 'entrega_efectivo')->where('documento_id', $modelo->id)
            ->orderByRaw("CASE WHEN tipo = 'recepcion_entrega' THEN 0 ELSE 1 END")->firstOrFail();

        return ComprobantesControlador::respuestaPdf($comprobantes->pdf($comprobante), $modelo->folio);
    }

    /** Exportación CSV (cursor) de entregas por rango de registro. */
    public function exportar(Request $request): StreamedResponse
    {
        $this->autorizar($request, Permisos::ENTREGA_EXPORTAR);
        $filtros = $request->validate(['desde' => ['required', 'date'], 'hasta' => ['required', 'date', 'after_or_equal:desde']]);
        $consulta = EntregaEfectivo::query()->whereBetween('registrada_en', [$filtros['desde'].' 00:00:00', $filtros['hasta'].' 23:59:59'])->orderBy('id');

        return response()->streamDownload(function () use ($consulta) {
            $salida = fopen('php://output', 'wb');
            if ($salida === false) {
                return;
            }
            fputcsv($salida, ['folio', 'estado', 'caja', 'entrego', 'recibio', 'monto', 'monto_recibido', 'diferencia', 'destino', 'registrada_en', 'recibida_en', 'motivo_rechazo'], ',', '"', '');
            foreach ($consulta->lazyById(500) as $e) {
                /** @var EntregaEfectivo $e */
                $p = PresentadorCaja::entrega($e);
                fputcsv($salida, [$p['folio'], $p['estado'], Caja::query()->whereKey($e->caja_id)->value('codigo'), $p['entregado_por_uuid'], $p['recibido_por_uuid'],
                    $p['monto'], $p['monto_recibido'], $p['diferencia_recepcion'], $p['destino'], $p['registrada_en'], $p['recibida_en'], $p['motivo_rechazo']], ',', '"', '');
            }
            fclose($salida);
        }, 'entregas-efectivo.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function buscar(string $uuid): EntregaEfectivo
    {
        return EntregaEfectivo::query()->where('uuid', $uuid)->first()
            ?? throw new ErrorCaja('entrega_no_encontrada', 'Entrega de efectivo no encontrada.', null, 404);
    }
}
