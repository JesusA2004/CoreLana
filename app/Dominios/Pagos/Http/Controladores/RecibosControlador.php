<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Http\Recursos\PresentadorPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\Recibo;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ServicioRecibos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Recibos oficiales: consulta, PDF original, reimpresión (PDF con marca o ticket) y validación pública por QR. */
final class RecibosControlador extends ControladorPagos
{
    public function show(Request $request, string $recibo): JsonResponse
    {
        [$modelo, $pago] = $this->buscar($recibo);
        $this->autorizar($request, Permisos::RECIBO_VER, $pago->ambito());

        return response()->json(['data' => PresentadorPago::recibo($modelo)]);
    }

    public function pdf(Request $request, string $recibo, ServicioRecibos $recibos): Response
    {
        [$modelo, $pago] = $this->buscar($recibo);
        $this->autorizar($request, Permisos::RECIBO_DESCARGAR, $pago->ambito());

        return self::respuestaPdf($recibos->pdf($modelo), 'recibo_'.$modelo->folio.'.pdf', $modelo->pdf_sha256);
    }

    /** POST /recibos/{uuid}/reimpresiones — formato pdf (descarga con marca «REIMPRESIÓN n») o ticket (JSON). */
    public function reimprimir(Request $request, string $recibo, ServicioRecibos $recibos): Response|JsonResponse
    {
        $d = $request->validate(['formato' => ['nullable', 'in:pdf,ticket'], 'motivo' => ['nullable', 'string', 'max:300']]);
        [$modelo, $pago] = $this->buscar($recibo);
        $usuario = $this->autorizar($request, Permisos::RECIBO_REIMPRIMIR, $pago->ambito());
        $dispositivo = $this->dispositivo($usuario);
        $r = $recibos->reimprimir($modelo, $usuario, $d['formato'] ?? 'pdf', $d['motivo'] ?? null, $dispositivo);
        if ($r['pdf'] !== null) {
            return self::respuestaPdf($r['pdf'], 'recibo_'.$modelo->folio.'_reimpresion_'.$r['numero'].'.pdf');
        }

        return response()->json(['data' => ['numero' => $r['numero'], 'comprobante' => $r['comprobante']->aArreglo()]], 201);
    }

    /**
     * GET /pagos/validar-recibo/{empresa}/{recibo} (URL firmada del QR, sin sesión). Responde solo
     * datos no sensibles: folio, importe, fecha y si el pago sigue vigente.
     */
    public function validar(string $empresa, string $recibo): JsonResponse
    {
        $empresaId = Empresa::query()->where('uuid', $empresa)->value('id');
        if ($empresaId === null) {
            throw ErrorPago::noEncontrado('Recibo');
        }

        return $this->contexto->ejecutarEn((int) $empresaId, function () use ($recibo) {
            [$modelo, $pago] = $this->buscar($recibo);
            $contrato = (string) ($modelo->datos['credito']['numero_contrato'] ?? '');

            return response()->json(['data' => [
                'valido' => true,
                'folio' => $modelo->folio,
                'monto' => (string) $modelo->monto,
                'fecha_valor' => $pago->fecha_valor->toDateString(),
                'emitido_en' => $modelo->emitido_en->toIso8601String(),
                'contrato' => $contrato === '' ? null : str_repeat('*', max(0, mb_strlen($contrato) - 4)).mb_substr($contrato, -4),
                'vigente' => $pago->estado !== EstadoPago::Reversado,
                'estado_pago' => $pago->estado->value,
            ]])->header('Cache-Control', 'no-store');
        });
    }

    /** @return array{0: Recibo, 1: Pago} */
    private function buscar(string $uuid): array
    {
        /** @var Recibo|null $recibo */
        $recibo = Recibo::query()->where('uuid', $uuid)->first();
        if ($recibo === null) {
            throw ErrorPago::noEncontrado('Recibo');
        }
        /** @var Pago $pago */
        $pago = Pago::query()->findOrFail($recibo->pago_id);

        return [$recibo, $pago];
    }
}
