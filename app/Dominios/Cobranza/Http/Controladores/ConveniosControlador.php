<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Http\Controladores;

use App\Dominios\Cobranza\Enums\EstadoConvenio;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Http\Recursos\PresentadorCobranza;
use App\Dominios\Cobranza\Modelos\ConvenioPago;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\ServicioConvenios;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Convenios de pago: alta, autorización (límite por monto + segregación), PDF, cancelación y escalamiento.
 */
final class ConveniosControlador extends ControladorCobranza
{
    public function index(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CONVENIO_VER);
        $datos = $request->validate([
            'credito_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoConvenio::class)],
        ]);
        $q = ConvenioPago::query()->orderByDesc('id');
        if (isset($datos['credito_uuid'])) {
            $q->where('credito_id', $this->credito($datos['credito_uuid'])->id);
        }
        if (isset($datos['estado'])) {
            $q->where('estado', $datos['estado']);
        }
        $this->filtrarPorAlcance($q->getQuery(), $usuario, Permisos::CONVENIO_VER, 'sucursal_id');
        $pagina = $q->paginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (ConvenioPago $c) => PresentadorCobranza::convenio($c))->all(),
            'meta' => ['total' => $pagina->total(), 'pagina' => $pagina->currentPage(), 'por_pagina' => $pagina->perPage()],
        ]);
    }

    public function store(Request $request, ServicioConvenios $servicio): JsonResponse
    {
        $datos = $request->validate([
            'credito_uuid' => ['required', 'uuid'],
            'motivo' => ['required', 'string', 'min:3', 'max:1000'],
            'pagos' => ['required', 'array', 'min:1', 'max:60'],
            'pagos.*.fecha' => ['required', 'date_format:Y-m-d'],
            'pagos.*.monto' => self::REGLA_MONTO,
        ]);
        $credito = $this->credito($datos['credito_uuid']);
        try {
            $total = Decimal::cero();
            foreach ($datos['pagos'] as $p) {
                $total = $total->plus(Decimal::desdeEntrada($p['monto']));
            }
        } catch (InvalidArgumentException $e) {
            throw new ErrorCobranza('monto_invalido', $e->getMessage());
        }
        $usuario = $this->autorizar($request, Permisos::CONVENIO_CREAR, $credito->ambito());
        $calendario = array_map(fn (array $p) => ['fecha' => (string) $p['fecha'], 'monto' => (string) $p['monto']], array_values($datos['pagos']));

        return response()->json(['data' => PresentadorCobranza::convenio($servicio->crear($usuario, $credito, $calendario, $datos['motivo']))], 201);
    }

    public function show(Request $request, string $convenio): JsonResponse
    {
        $c = $this->convenio($convenio);
        $this->autorizar($request, Permisos::CONVENIO_VER, $c->ambito());

        return response()->json(['data' => PresentadorCobranza::convenio($c)]);
    }

    public function autorizarConvenio(Request $request, string $convenio, ServicioConvenios $servicio): JsonResponse
    {
        $c = $this->convenio($convenio);

        return response()->json(['data' => PresentadorCobranza::convenio($servicio->autorizar($c, $this->usuario($request)))]);
    }

    public function pdf(Request $request, string $convenio, ServicioConvenios $servicio): StreamedResponse
    {
        $c = $this->convenio($convenio);
        $usuario = $this->autorizar($request, Permisos::CONVENIO_PDF, $c->ambito());
        if ($c->estado === EstadoConvenio::PendienteAutorizacion) {
            throw new ErrorCobranza('convenio_no_autorizado', 'El PDF se emite al autorizar el convenio.', null, 409);
        }
        $documento = DB::transaction(fn () => $servicio->generarPdf($c, $usuario->id));

        return Storage::disk($documento->disco)->download($documento->ruta, 'convenio-'.$c->folio.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function cancelar(Request $request, string $convenio, ServicioConvenios $servicio): JsonResponse
    {
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:500']]);
        $c = $this->convenio($convenio);
        $usuario = $this->autorizar($request, Permisos::CONVENIO_CANCELAR, $c->ambito());

        return response()->json(['data' => PresentadorCobranza::convenio($servicio->cancelar($c, $usuario, $datos['motivo']))]);
    }

    public function escalar(Request $request, string $convenio, ServicioConvenios $servicio): JsonResponse
    {
        $datos = $request->validate([
            'solicitud_reestructura_uuid' => ['required', 'uuid'],
            'motivo' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $c = $this->convenio($convenio);
        $usuario = $this->autorizar($request, Permisos::CONVENIO_ESCALAR, $c->ambito());

        return response()->json(['data' => PresentadorCobranza::convenio($servicio->escalar($c, $usuario, $datos['solicitud_reestructura_uuid'], $datos['motivo']))]);
    }

    private function convenio(string $uuid): ConvenioPago
    {
        /** @var ConvenioPago|null $c */
        $c = ConvenioPago::query()->where('uuid', $uuid)->first();

        return $c ?? throw ErrorCobranza::noEncontrado('El convenio');
    }
}
