<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Http\Recursos\PresentadorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\ComprobanteCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioComprobantesCaja;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as RespuestaHttp;

/**
 * Comprobantes de caja (datos congelados), PDF (App\Nucleo\Documentos, vista pdf.caja.comprobante)
 * y reimpresión con bitácora.
 */
final class ComprobantesControlador extends ControladorCaja
{
    public function show(Request $request, string $comprobante): JsonResponse
    {
        $modelo = $this->buscar($comprobante);
        $this->autorizar($request, Permisos::COMPROBANTE_VER, Caja::query()->findOrFail($modelo->caja_id));

        return response()->json(['data' => PresentadorCaja::comprobante($modelo)]);
    }

    /** PDF original del comprobante (primera impresión). */
    public function pdf(Request $request, string $comprobante, ServicioComprobantesCaja $servicio): RespuestaHttp
    {
        $modelo = $this->buscar($comprobante);
        $this->autorizar($request, Permisos::COMPROBANTE_VER, Caja::query()->findOrFail($modelo->caja_id));

        return self::respuestaPdf($servicio->pdf($modelo), $modelo->folio);
    }

    /**
     * Reimpresión: queda en bitácora (quién, cuándo, motivo, número). `formato=pdf` devuelve el PDF
     * con la leyenda "REIMPRESIÓN n"; por omisión los datos JSON.
     */
    public function reimprimir(Request $request, string $comprobante, ServicioComprobantesCaja $servicio): RespuestaHttp
    {
        $modelo = $this->buscar($comprobante);
        $usuario = $this->autorizar($request, Permisos::COMPROBANTE_REIMPRIMIR, Caja::query()->findOrFail($modelo->caja_id));
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500'], 'formato' => ['nullable', 'in:json,pdf']]);

        [$resultado, $numero] = $servicio->reimprimir($modelo->uuid, $usuario, $datos['motivo']);

        if (($datos['formato'] ?? 'json') === 'pdf') {
            return self::respuestaPdf($servicio->pdf($resultado, $numero), $resultado->folio.'-R'.$numero);
        }

        return response()->json(['data' => PresentadorCaja::comprobante($resultado, $numero)]);
    }

    public static function respuestaPdf(string $bytes, string $nombre): Response
    {
        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9\-_]/', '', $nombre).'.pdf"',
        ]);
    }

    private function buscar(string $uuid): ComprobanteCaja
    {
        return ComprobanteCaja::query()->where('uuid', $uuid)->first()
            ?? throw new ErrorCaja('comprobante_no_encontrado', 'Comprobante no encontrado.', null, 404);
    }
}
