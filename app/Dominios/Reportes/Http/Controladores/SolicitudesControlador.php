<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Dominios\Reportes\Enums\FormatoReporte;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Modelos\SolicitudReporte;
use App\Dominios\Reportes\Modelos\VistaReporte;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\ServicioSolicitudesReporte;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Solicitudes de reporte: solicitar (asíncrono, 202), listar, detalle, progreso (ETag + caché corta),
 * cancelar y enlace temporal de descarga. Un usuario ve las suyas; con solicitud.ver_todas, las de la empresa.
 */
final class SolicitudesControlador extends ControladorReportes
{
    public function store(Request $request, ServicioSolicitudesReporte $servicio): JsonResponse
    {
        $usuario = $this->usuario($request);
        $d = $request->validate([
            'tipo' => ['required', 'string', 'max:60'],
            'formato' => ['required', Rule::in(array_map(fn (FormatoReporte $f) => $f->value, FormatoReporte::cases()))],
            'parametros' => ['nullable', 'array'],
            'vista' => ['nullable', 'uuid'],
            'diseno' => ['nullable', 'array'],
        ]);
        $vista = isset($d['vista']) ? VistaReporte::query()->where('uuid', $d['vista'])->firstOrFail() : null;
        $solicitud = $servicio->solicitar($usuario, $d['tipo'], $d['parametros'] ?? [], FormatoReporte::from($d['formato']), $vista, $d['diseno'] ?? null);

        return response()->json(['data' => $solicitud->aArreglo() + ['posicion_en_cola' => $servicio->posicionEnCola($solicitud)]], $solicitud->wasRecentlyCreated ? 202 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::SOLICITUD_VER_PROPIAS);
        $todas = $request->boolean('todas');
        if ($todas) {
            $this->autorizador->verificar($usuario, Permisos::SOLICITUD_VER_TODAS);
        }
        $pagina = SolicitudReporte::query()
            ->when(! $todas, fn ($q) => $q->where('solicitado_por', $usuario->id))
            ->when($request->query('estado'), fn ($q, $e) => $q->where('estado', $e))
            ->when($request->query('tipo'), fn ($q, $t) => $q->where('tipo_reporte', $t))
            ->orderByDesc('id')->cursorPaginate(30);

        return response()->json([
            'data' => array_map(fn (SolicitudReporte $s) => $s->aArreglo(), $pagina->items()),
            'siguiente' => $pagina->nextCursor()?->encode(),
        ]);
    }

    public function show(Request $request, SolicitudReporte $solicitud, ServicioSolicitudesReporte $servicio): JsonResponse
    {
        $this->visible($request, $solicitud);

        return response()->json(['data' => $solicitud->aArreglo() + ['posicion_en_cola' => $servicio->posicionEnCola($solicitud)]]);
    }

    /** Sondeo ligero de progreso: ETag por estado/procesados; 304 si no cambió; caché privada de 2 s. */
    public function progreso(Request $request, SolicitudReporte $solicitud, ServicioSolicitudesReporte $servicio): JsonResponse|Response
    {
        $this->visible($request, $solicitud);
        $datos = [
            'uuid' => $solicitud->uuid,
            'estado' => $solicitud->estado->value,
            'procesados' => $solicitud->procesados,
            'total' => $solicitud->total,
            'porcentaje' => $solicitud->porcentaje(),
            'posicion_en_cola' => $servicio->posicionEnCola($solicitud),
            'cancelacion_solicitada' => $solicitud->cancelacion_solicitada_en !== null,
            'error' => $solicitud->error,
        ];
        $etag = '"'.sha1((string) json_encode($datos)).'"';
        $cabeceras = ['ETag' => $etag, 'Cache-Control' => 'private, max-age=2'];
        if (in_array($etag, array_map('trim', explode(',', (string) $request->header('If-None-Match', ''))), true)) {
            return response('', 304, $cabeceras);
        }

        return response()->json(['data' => $datos], 200, $cabeceras);
    }

    public function cancelar(Request $request, SolicitudReporte $solicitud, ServicioSolicitudesReporte $servicio): JsonResponse
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $solicitud->solicitado_por === $usuario->id ? Permisos::SOLICITUD_CANCELAR : Permisos::SOLICITUD_CANCELAR_TODAS);

        return response()->json(['data' => $servicio->cancelar($solicitud, $usuario)->aArreglo()]);
    }

    public function enlace(Request $request, SolicitudReporte $solicitud, ServicioSolicitudesReporte $servicio): JsonResponse
    {
        $usuario = $this->visible($request, $solicitud);
        $this->autorizador->verificar($usuario, Permisos::SOLICITUD_DESCARGAR);

        return response()->json(['data' => $servicio->enlaceDescarga($solicitud, $usuario)]);
    }

    private function visible(Request $request, SolicitudReporte $solicitud): User
    {
        $usuario = $this->exigirPermiso($request, Permisos::SOLICITUD_VER_PROPIAS);
        if ($solicitud->solicitado_por !== $usuario->id && ! $this->autorizador->puede($usuario, Permisos::SOLICITUD_VER_TODAS)) {
            throw new ErrorReportes('solicitud_ajena', 'Reporte no encontrado.', null, 404);
        }

        return $usuario;
    }
}
