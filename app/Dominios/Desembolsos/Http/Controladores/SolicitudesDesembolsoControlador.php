<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Http\Controladores;

use App\Dominios\Desembolsos\Datos\DatosDescuentoManual;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Dominios\Desembolsos\Http\Recursos\PresentadorDesembolsos;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsos;
use App\Dominios\Desembolsos\Servicios\ServicioDispersion;
use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Solicitudes de desembolso: consulta, alta manual, edición en pendiente, autorización, recotización,
 * cancelación y ejecución (efectivo, SPEI, cheque / orden de pago). Las ejecuciones exigen Idempotency-Key.
 */
final class SolicitudesDesembolsoControlador extends ControladorDesembolsos
{
    public function index(Request $request): JsonResponse
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, Permisos::SOLICITUD_VER);
        $f = $request->validate([
            'estado' => ['nullable', Rule::enum(EstadoSolicitudDesembolso::class)],
            'metodo' => ['nullable', Rule::enum(MetodoDesembolso::class)],
            'sucursal' => ['nullable', 'uuid'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'por_pagina' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $visibles = $this->sucursalesVisibles($usuario, Permisos::SOLICITUD_VER);
        $pagina = SolicitudDesembolso::query()
            ->when($visibles !== null, fn (Builder $q) => $q->whereIn('sucursal_id', $visibles === [] ? [0] : $visibles))
            ->when($f['estado'] ?? null, fn (Builder $q, $v) => $q->where('estado', $v))
            ->when($f['metodo'] ?? null, fn (Builder $q, $v) => $q->where('metodo', $v))
            ->when($f['sucursal'] ?? null, fn (Builder $q, $v) => $q->whereIn('sucursal_id', Sucursal::query()->where('uuid', $v)->select('id')))
            ->when($f['desde'] ?? null, fn (Builder $q, $v) => $q->where('fecha_programada', '>=', $v))
            ->when($f['hasta'] ?? null, fn (Builder $q, $v) => $q->where('fecha_programada', '<=', $v))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($f['por_pagina'] ?? 25));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (SolicitudDesembolso $s) => PresentadorDesembolsos::solicitud($s))->all(),
            'siguiente' => $pagina->nextCursor()?->encode(),
        ]);
    }

    public function show(Request $request, string $solicitud): JsonResponse
    {
        $usuario = $this->usuario($request);
        $s = $this->solicitud($solicitud);
        $this->autorizador->verificar($usuario, Permisos::SOLICITUD_VER, $s->ambito());
        $completa = false;
        if ($request->boolean('clabe') && $s->beneficiario_clabe_hash !== null) {
            $this->autorizador->verificar($usuario, Permisos::SOLICITUD_VER_CLABE, $s->ambito());
            app(Auditoria::class)->registrar('desembolsos.solicitud.ver_clabe', $s);
            $completa = true;
        }

        return response()->json(['data' => PresentadorDesembolsos::solicitud($s, true, $completa)]);
    }

    public function store(Request $request, ServicioSolicitudesDesembolso $servicio): JsonResponse
    {
        $d = $request->validate(['solicitud_credito' => ['required', 'uuid']]);
        $s = $servicio->crearDesdeSolicitudCredito($d['solicitud_credito'], $this->usuario($request), 'manual');

        return response()->json(['data' => PresentadorDesembolsos::solicitud($s, true)], $s->wasRecentlyCreated ? 201 : 200);
    }

    public function entrega(Request $request, string $solicitud, ServicioSolicitudesDesembolso $servicio): JsonResponse
    {
        $d = $request->validate([
            'metodo' => ['sometimes', Rule::enum(MetodoDesembolso::class)],
            'clabe' => ['sometimes', 'nullable', 'string', 'max:30'],
            'beneficiario_nombre' => ['sometimes', 'nullable', 'string', 'max:250'],
            'cuenta_bancaria' => ['sometimes', 'uuid'],
            'fecha_programada' => ['sometimes', 'date_format:Y-m-d'],
            'referencia' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $s = $servicio->actualizarEntrega($this->solicitud($solicitud), $d, $this->usuario($request));

        return response()->json(['data' => PresentadorDesembolsos::solicitud($s, true)]);
    }

    public function agregarDescuento(Request $request, string $solicitud, ServicioSolicitudesDesembolso $servicio): JsonResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in([TipoDescuento::LiquidacionCredito->value, TipoDescuento::GarantiaLiquida->value, TipoDescuento::Otro->value])],
            'monto' => ['required_unless:tipo,liquidacion_credito', ...self::REGLA_MONTO],
            'descripcion' => ['nullable', 'string', 'max:250'],
            'codigo' => ['nullable', 'string', 'max:60'],
            'credito' => ['required_if:tipo,liquidacion_credito', 'uuid'],
        ]);
        $s = $this->solicitud($solicitud);
        $servicio->agregarDescuento($s, new DatosDescuentoManual(TipoDescuento::from($d['tipo']), $d['monto'] ?? null, $d['descripcion'] ?? null, $d['credito'] ?? null, $d['codigo'] ?? null), $this->usuario($request));

        return response()->json(['data' => PresentadorDesembolsos::solicitud($s->refresh(), true)], 201);
    }

    public function quitarDescuento(Request $request, string $solicitud, string $descuento, ServicioSolicitudesDesembolso $servicio): JsonResponse
    {
        $s = $servicio->quitarDescuento($this->solicitud($solicitud), $descuento, $this->usuario($request));

        return response()->json(['data' => PresentadorDesembolsos::solicitud($s, true)]);
    }

    public function autorizar(Request $request, string $solicitud, ServicioSolicitudesDesembolso $servicio): JsonResponse
    {
        $d = $request->validate(['comentario' => ['nullable', 'string', 'max:500']]);
        $s = $servicio->autorizar($this->solicitud($solicitud), $this->usuario($request), $d['comentario'] ?? null);

        return response()->json(['data' => PresentadorDesembolsos::solicitud($s, true)]);
    }

    public function recotizar(Request $request, string $solicitud, ServicioSolicitudesDesembolso $servicio): JsonResponse
    {
        $d = $request->validate(['fecha' => ['required', 'date_format:Y-m-d']]);
        $s = $servicio->recotizar($this->solicitud($solicitud), $d['fecha'], $this->usuario($request));

        return response()->json(['data' => PresentadorDesembolsos::solicitud($s, true)]);
    }

    public function cancelar(Request $request, string $solicitud, ServicioSolicitudesDesembolso $servicio): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500'], 'cancelar_credito' => ['sometimes', 'boolean']]);
        $s = $servicio->cancelar($this->solicitud($solicitud), $this->usuario($request), $d['motivo'], (bool) ($d['cancelar_credito'] ?? false));

        return response()->json(['data' => PresentadorDesembolsos::solicitud($s, true)]);
    }

    public function ejecutarEfectivo(Request $request, string $solicitud, ServicioDesembolsos $servicio): JsonResponse
    {
        $clave = $this->clave($request);
        $d = $request->validate(['caja' => ['nullable', 'uuid'], 'fecha_valor' => ['nullable', 'date_format:Y-m-d']]);
        $r = $servicio->ejecutarEfectivo($this->solicitud($solicitud), $this->usuario($request), $clave, $d['caja'] ?? null, $d['fecha_valor'] ?? null);

        return response()->json(['data' => $r->aArreglo()], $r->ejecutado() ? 200 : 202);
    }

    public function ejecutarSpei(Request $request, string $solicitud, ServicioDispersion $servicio): JsonResponse
    {
        $r = $servicio->ejecutarSpei($this->solicitud($solicitud), $this->usuario($request), $this->clave($request));

        return response()->json(['data' => $r->aArreglo()], $r->ejecutado() ? 200 : 202);
    }

    public function ejecutarDocumento(Request $request, string $solicitud, ServicioDesembolsos $servicio): JsonResponse
    {
        $clave = $this->clave($request);
        $d = $request->validate(['referencia' => ['required', 'string', 'max:60'], 'fecha_valor' => ['nullable', 'date_format:Y-m-d']]);
        $r = $servicio->ejecutarDocumento($this->solicitud($solicitud), $this->usuario($request), $clave, $d['referencia'], $d['fecha_valor'] ?? null);

        return response()->json(['data' => $r->aArreglo()]);
    }

    public function reintentar(Request $request, string $solicitud, ServicioDispersion $servicio): JsonResponse
    {
        $d = $request->validate(['motivo' => ['nullable', 'string', 'max:500']]);
        $s = $servicio->reintentar($this->solicitud($solicitud), $this->usuario($request), $d['motivo'] ?? null);

        return response()->json(['data' => PresentadorDesembolsos::solicitud($s, true)]);
    }

    public function reaplicar(Request $request, string $solicitud, ServicioDispersion $servicio): JsonResponse
    {
        $r = $servicio->reaplicar($this->solicitud($solicitud), $this->usuario($request));

        return response()->json(['data' => $r->aArreglo()]);
    }
}
