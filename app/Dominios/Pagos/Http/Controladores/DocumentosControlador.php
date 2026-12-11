<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Http\Controladores;

use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Http\Recursos\PresentadorPago;
use App\Dominios\Pagos\Modelos\LoteDocumentosPago;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ServicioDocumentosPago;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/** Estado de cuenta e historial (PDF síncrono con caché por contenido; JSON) y lotes ZIP asíncronos. */
final class DocumentosControlador extends ControladorPagos
{
    public function estadoCuenta(Request $request, string $credito, ServicioDocumentosPago $documentos): Response|JsonResponse
    {
        $d = $request->validate(['desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d'], 'formato' => ['nullable', 'in:pdf,json']]);
        $modelo = $this->buscarCredito($credito);
        if (($d['formato'] ?? 'pdf') === 'json') {
            $this->autorizar($request, Permisos::ESTADO_CUENTA_GENERAR, $modelo->ambito());

            return response()->json(['data' => $documentos->datosEstadoCuenta($modelo, $d['desde'] ?? null, $d['hasta'] ?? null)]);
        }
        $usuario = $this->autorizar($request, Permisos::ESTADO_CUENTA_DESCARGAR, $modelo->ambito());
        $doc = $documentos->pdf('estado_cuenta', $modelo, $d['desde'] ?? null, $d['hasta'] ?? null, $usuario);

        return self::respuestaPdf($doc['pdf'], $doc['nombre'], $doc['sha256']);
    }

    public function historial(Request $request, string $credito, ServicioDocumentosPago $documentos): Response|JsonResponse
    {
        $formato = $request->validate(['formato' => ['nullable', 'in:pdf,json']])['formato'] ?? 'pdf';
        $modelo = $this->buscarCredito($credito);
        if ($formato === 'json') {
            $this->autorizar($request, Permisos::HISTORIAL_VER, $modelo->ambito());

            return response()->json(['data' => $documentos->datosHistorial($modelo)]);
        }
        $usuario = $this->autorizar($request, Permisos::HISTORIAL_DESCARGAR, $modelo->ambito());
        $doc = $documentos->pdf('historial', $modelo, null, null, $usuario);

        return self::respuestaPdf($doc['pdf'], $doc['nombre'], $doc['sha256']);
    }

    public function crearLote(Request $request, ServicioDocumentosPago $documentos): JsonResponse
    {
        $d = $request->validate([
            'tipo' => ['required', 'in:estado_cuenta,historial'],
            'creditos' => ['required', 'array', 'min:1', 'max:2000'],
            'creditos.*' => ['uuid'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $usuario = $this->autorizar($request, Permisos::ESTADO_CUENTA_LOTE);
        $lote = $documentos->solicitarLote($d['tipo'], array_values($d['creditos']), $d['desde'] ?? null, $d['hasta'] ?? null, $usuario);

        return response()->json(['data' => PresentadorPago::lote($lote)], 202);
    }

    public function verLote(Request $request, string $lote): JsonResponse
    {
        $this->autorizar($request, Permisos::ESTADO_CUENTA_LOTE);

        return response()->json(['data' => PresentadorPago::lote($this->buscarLote($lote))]);
    }

    public function descargarLote(Request $request, string $lote): Response
    {
        $this->autorizar($request, Permisos::ESTADO_CUENTA_LOTE);
        $modelo = $this->buscarLote($lote);
        if ($modelo->ruta_zip === null || $modelo->disco === null) {
            throw new ErrorPago('lote_no_disponible', 'El lote aún no termina.', ['estado' => $modelo->estado->value], 409);
        }

        return response((string) Storage::disk($modelo->disco)->get($modelo->ruta_zip), 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="documentos_'.$modelo->uuid.'.zip"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function buscarLote(string $uuid): LoteDocumentosPago
    {
        return LoteDocumentosPago::query()->where('uuid', $uuid)->first() ?? throw ErrorPago::noEncontrado('Lote');
    }
}
