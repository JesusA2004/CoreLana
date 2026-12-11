<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Http\Controladores;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Http\Recursos\PresentadorPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\Recibo;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ServicioDocumentosPago;
use App\Dominios\Pagos\Servicios\ServicioRecibos;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * API de la app del cliente: SOLO sus propios créditos (usuario tipo cliente ligado a su persona).
 * Pagos, recibos (PDF), estado de cuenta e historial. Respuestas con Cache-Control: no-store.
 */
final class ClienteControlador extends ControladorPagos
{
    public function pagos(Request $request): JsonResponse
    {
        $usuario = $this->cliente($request);
        $pagos = Pago::query()->where('persona_id', $usuario->persona_id)->orderByDesc('fecha_valor')->orderByDesc('id')->limit(200)
            ->with('recibo:id,pago_id,uuid,folio')->get();

        return response()->json(['data' => $pagos->map(fn (Pago $p) => [
            'uuid' => $p->uuid, 'folio' => $p->folio, 'estado' => $p->estado->value, 'monto' => (string) $p->monto,
            'fecha_valor' => $p->fecha_valor->toDateString(),
            'credito_uuid' => Credito::query()->whereKey($p->credito_id)->value('uuid'),
            'recibo' => $p->recibo === null ? null : ['uuid' => $p->recibo->uuid, 'folio' => $p->recibo->folio],
        ])->all()])->header('Cache-Control', 'no-store');
    }

    public function recibo(Request $request, string $recibo): JsonResponse
    {
        $modelo = $this->reciboPropio($this->cliente($request), $recibo);

        return response()->json(['data' => PresentadorPago::recibo($modelo)])->header('Cache-Control', 'no-store');
    }

    public function reciboPdf(Request $request, string $recibo, ServicioRecibos $recibos): Response
    {
        $modelo = $this->reciboPropio($this->cliente($request), $recibo);

        return self::respuestaPdf($recibos->pdf($modelo), 'recibo_'.$modelo->folio.'.pdf', $modelo->pdf_sha256);
    }

    public function estadoCuenta(Request $request, string $credito, ServicioDocumentosPago $documentos): Response
    {
        $d = $request->validate(['desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d']]);
        $usuario = $this->cliente($request);
        $doc = $documentos->pdf('estado_cuenta', $this->creditoPropio($usuario, $credito), $d['desde'] ?? null, $d['hasta'] ?? null, $usuario);

        return self::respuestaPdf($doc['pdf'], $doc['nombre'], $doc['sha256']);
    }

    public function historial(Request $request, string $credito, ServicioDocumentosPago $documentos): JsonResponse
    {
        $usuario = $this->cliente($request);

        return response()->json(['data' => $documentos->datosHistorial($this->creditoPropio($usuario, $credito))])->header('Cache-Control', 'no-store');
    }

    private function cliente(Request $request): User
    {
        $usuario = $this->autorizar($request, Permisos::CLIENTE_CONSULTAR);
        if ($usuario->tipo_usuario !== 'cliente' || $usuario->persona_id === null) {
            throw new ErrorPago('solo_clientes', 'Esta API es exclusiva de la app del cliente.', null, 403);
        }

        return $usuario;
    }

    private function creditoPropio(User $usuario, string $uuid): Credito
    {
        return Credito::query()->where('uuid', $uuid)->where('persona_id', $usuario->persona_id)->first()
            ?? throw new ErrorPago('credito_no_encontrado', 'Crédito no encontrado.', null, 404);
    }

    private function reciboPropio(User $usuario, string $uuid): Recibo
    {
        /** @var Recibo|null $recibo */
        $recibo = Recibo::query()->where('uuid', $uuid)
            ->whereIn('pago_id', Pago::query()->select('id')->where('persona_id', $usuario->persona_id))->first();

        return $recibo ?? throw ErrorPago::noEncontrado('Recibo');
    }
}
