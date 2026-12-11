<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Http\Controladores;

use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Http\Recursos\PresentadorCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Permisos;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use App\Dominios\Tesoreria\Servicios\ResolutorCuentaDeposito;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API de la app cliente: SOLO los créditos de la persona del usuario (tipo_usuario = cliente).
 * Un crédito ajeno responde 404 (no se revela su existencia). Respuestas con Cache-Control: no-store.
 */
final class ClienteCreditosControlador extends ControladorCreditos
{
    public function index(Request $request): JsonResponse
    {
        $usuario = $this->cliente($request);
        $lista = Credito::query()->with('saldo')->where('persona_id', $usuario->persona_id)
            ->where('estado', '<>', 'cancelado')->orderByDesc('id')->get();

        return $this->sinCache(['data' => $lista->map(fn (Credito $c) => PresentadorCredito::credito($c))->all()]);
    }

    public function show(Request $request, string $credito): JsonResponse
    {
        return $this->sinCache(['data' => CreditosControlador::estadoDeCuenta($this->propio($request, $credito))]);
    }

    public function calendario(Request $request, string $credito): JsonResponse
    {
        $c = $this->propio($request, $credito);
        $cuotas = Cuota::query()->with('conceptos')->where('credito_id', $c->id)->where('vigente', true)->orderBy('numero')->get();

        return $this->sinCache(['data' => $cuotas->map(fn (Cuota $q) => PresentadorCredito::cuota($q))->all()]);
    }

    public function saldo(Request $request, string $credito): JsonResponse
    {
        $c = $this->propio($request, $credito);

        return $this->sinCache(['data' => $c->saldo !== null ? PresentadorCredito::saldo($c->saldo) : null]);
    }

    /** Cuenta de depósito vigente leída en tiempo real de Tesorería + referencia de pago del crédito. */
    public function cuentaDeposito(Request $request, string $credito, ResolutorCuentaDeposito $resolutor, GeneradorReferenciaPago $referencias): JsonResponse
    {
        $c = $this->propio($request, $credito);
        $cuenta = $resolutor->paraCredito($c->id);
        $referencia = $referencias->vigente('credito', $c->id) ?? $referencias->generar('credito', $c->id, $c->uuid);

        return $this->sinCache(['data' => [
            'credito_uuid' => $c->uuid,
            'numero_contrato' => $c->numero_contrato,
            'referencia_pago' => $referencia->referencia,
            'cuenta' => $cuenta?->aArreglo(true),
        ]]);
    }

    private function cliente(Request $request): User
    {
        $usuario = $this->usuario($request);
        if ($usuario->tipo_usuario !== 'cliente' || $usuario->persona_id === null) {
            throw new ErrorCredito('solo_clientes', 'Este recurso es exclusivo de la app cliente.', null, 403);
        }
        $this->autorizador->verificar($usuario, Permisos::CLIENTE_CONSULTAR);

        return $usuario;
    }

    private function propio(Request $request, string $uuid): Credito
    {
        $usuario = $this->cliente($request);
        /** @var Credito|null $c */
        $c = Credito::query()->with('saldo')->where('uuid', $uuid)->where('persona_id', $usuario->persona_id)->first();

        return $c ?? throw ErrorCredito::noEncontrado();
    }

    /** @param array<string, mixed> $datos */
    private function sinCache(array $datos): JsonResponse
    {
        return response()->json($datos)->header('Cache-Control', 'no-store, private');
    }
}
