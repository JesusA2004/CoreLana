<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Http\Controladores;

use App\Dominios\Desembolsos\Acciones\InstalarReglasContablesDesembolsos;
use App\Dominios\Desembolsos\Datos\DatosDesembolsoCampo;
use App\Dominios\Desembolsos\Enums\EstadoRecepcionCampo;
use App\Dominios\Desembolsos\Http\Recursos\PresentadorDesembolsos;
use App\Dominios\Desembolsos\Modelos\RecepcionDesembolsoCampo;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Desembolsos\Servicios\GeneradorDocumentosDesembolso;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsoCampo;
use App\Dominios\Reportes\Enums\FormatoReporte;
use App\Dominios\Reportes\Servicios\ServicioSolicitudesReporte;
use App\Nucleo\Documentos\DocumentoGenerado;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Desembolsos ejecutados: consulta, comprobante (datos y PDF), tabla de amortización definitiva (PDF),
 * entregas de campo, exportación de colocación (vía Reportes, asíncrona) e instalación de reglas contables.
 */
final class DesembolsosControlador extends ControladorDesembolsos
{
    public function show(Request $request, string $desembolso): JsonResponse
    {
        $d = $this->desembolso($desembolso);
        $this->autorizador->verificar($this->usuario($request), Permisos::DESEMBOLSO_VER, $this->ambito($d->solicitud_desembolso_id));

        return response()->json(['data' => PresentadorDesembolsos::desembolso($d)]);
    }

    public function comprobante(Request $request, string $desembolso, GeneradorDocumentosDesembolso $generador): JsonResponse
    {
        $d = $this->desembolso($desembolso);
        $this->autorizador->verificar($this->usuario($request), Permisos::COMPROBANTE_VER, $this->ambito($d->solicitud_desembolso_id));

        return response()->json(['data' => ['folio' => $d->folio] + $generador->datosComprobante($d)]);
    }

    public function comprobantePdf(Request $request, string $desembolso, GeneradorDocumentosDesembolso $generador): StreamedResponse
    {
        return $this->descargar($generador->comprobante($this->desembolso($desembolso), $this->usuario($request)), 'comprobante');
    }

    public function tablaAmortizacionPdf(Request $request, string $desembolso, GeneradorDocumentosDesembolso $generador): StreamedResponse
    {
        return $this->descargar($generador->tablaAmortizacion($this->desembolso($desembolso), $this->usuario($request)), 'tabla-amortizacion');
    }

    /** Entrega de campo en línea (la app del gestor offline entra por Sincronización, mismo servicio). */
    public function registrarCampo(Request $request, ServicioDesembolsoCampo $servicio): JsonResponse
    {
        $d = $request->validate([
            'uuid_operacion' => ['required', 'uuid'],
            'solicitud' => ['required', 'uuid'],
            'fecha_entrega' => ['required', 'date_format:Y-m-d'],
            'monto' => ['required', ...self::REGLA_MONTO],
            'caja' => ['nullable', 'uuid'],
            'metadatos' => ['nullable', 'array'],
        ]);
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, Permisos::EJECUTAR_CAMPO);
        $r = $servicio->registrarDesembolsoCampo(new DatosDesembolsoCampo($d['uuid_operacion'], $d['solicitud'], $usuario, $d['fecha_entrega'], $d['monto'], $d['caja'] ?? null, null, null, $d['metadatos'] ?? []));

        return response()->json(['data' => [
            'recepcion_uuid' => $r->recepcionUuid, 'estado' => $r->estado, 'observaciones' => $r->observaciones,
            'desembolso_uuid' => $r->desembolsoUuid, 'credito_uuid' => $r->creditoUuid, 'repetida' => $r->repetida,
        ]], $r->repetida ? 200 : 201);
    }

    public function campo(Request $request): JsonResponse
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, Permisos::CAMPO_VER);
        $f = $request->validate(['estado' => ['nullable', Rule::enum(EstadoRecepcionCampo::class)], 'por_pagina' => ['nullable', 'integer', 'between:1,100']]);
        $visibles = $this->sucursalesVisibles($usuario, Permisos::CAMPO_VER);
        $pagina = RecepcionDesembolsoCampo::query()
            ->when($visibles !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereIn('solicitud_desembolso_id', SolicitudDesembolso::query()->whereIn('sucursal_id', $visibles === [] ? [0] : $visibles)->select('id'))->orWhere('gestor_usuario_id', $usuario->id)))
            ->when($f['estado'] ?? null, fn (Builder $q, $v) => $q->where('estado', $v))
            ->orderByDesc('id')->cursorPaginate((int) ($f['por_pagina'] ?? 25));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (RecepcionDesembolsoCampo $r) => PresentadorDesembolsos::recepcion($r))->all(),
            'siguiente' => $pagina->nextCursor()?->encode(),
        ]);
    }

    /** Solicita a Reportes (cola `reportes`) la exportación compatible Lendus de Colocación. */
    public function exportarColocacion(Request $request, ServicioSolicitudesReporte $reportes): JsonResponse
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, Permisos::COLOCACION_EXPORTAR);
        $d = $request->validate([
            'desde' => ['required_without:corte', 'date_format:Y-m-d'],
            'hasta' => ['required_without:corte', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'corte' => ['nullable', 'uuid'],
            'formato' => ['nullable', Rule::enum(FormatoReporte::class)],
        ]);
        $solicitud = $reportes->solicitar($usuario, 'colocacion_lendus', array_filter(['desde' => $d['desde'] ?? null, 'hasta' => $d['hasta'] ?? null, 'corte' => $d['corte'] ?? null]), FormatoReporte::from($d['formato'] ?? 'xlsx'));

        return response()->json(['data' => ['solicitud_reporte_uuid' => $solicitud->uuid, 'estado' => $solicitud->estado->value]], 202);
    }

    public function instalarReglas(Request $request, InstalarReglasContablesDesembolsos $accion): JsonResponse
    {
        $this->autorizador->verificar($this->usuario($request), Permisos::REGLAS_INSTALAR);

        return response()->json(['data' => ['agregadas' => $accion->ejecutar()]]);
    }

    private function ambito(int $solicitudId): ?AmbitoOperacion
    {
        return SolicitudDesembolso::query()->find($solicitudId)?->ambito();
    }

    private function descargar(DocumentoGenerado $documento, string $nombre): StreamedResponse
    {
        return Storage::disk($documento->disco)->download($documento->ruta, $nombre.'-'.basename($documento->ruta), ['Content-Type' => 'application/pdf']);
    }
}
