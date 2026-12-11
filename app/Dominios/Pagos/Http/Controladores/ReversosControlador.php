<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Http\Controladores;

use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Http\Recursos\PresentadorPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\ReversoPago;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ServicioReversosPago;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Reversos con autorización dual: solicitar → autorizar (otra persona) | rechazar. */
final class ReversosControlador extends ControladorPagos
{
    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::REVERSO_VER);
        $estado = $request->validate(['estado' => ['nullable', 'in:solicitado,ejecutado,rechazado']])['estado'] ?? null;
        $reversos = ReversoPago::query()->when($estado !== null, fn ($q) => $q->where('estado', $estado))->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $reversos->map(fn (ReversoPago $r) => PresentadorPago::reverso($r))->all()]);
    }

    public function solicitar(Request $request, string $pago, ServicioReversosPago $reversos): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);
        $modelo = $this->buscarPago($pago);
        $usuario = $this->autorizar($request, Permisos::REVERSO_SOLICITAR, $modelo->ambito(), $modelo->monto);

        return $this->idempotente($request, 'pagos.reverso_solicitar', $d + ['pago' => $pago], function () use ($reversos, $pago, $d, $usuario) {
            $r = $reversos->solicitar($pago, $d['motivo'], $usuario);

            return [PresentadorPago::reverso($r), $r];
        });
    }

    public function autorizarReverso(Request $request, string $reverso, ServicioReversosPago $reversos): JsonResponse
    {
        $modelo = $this->buscarReverso($reverso);
        // El permiso con monto, ámbito y segregación lo verifica el servicio (verificarAprobacion).
        $usuario = $this->usuario($request);

        return $this->idempotente($request, 'pagos.reverso_autorizar', ['reverso' => $reverso], function () use ($reversos, $modelo, $usuario) {
            $r = $reversos->autorizar($modelo->uuid, $usuario);

            return [PresentadorPago::reverso($r), $r];
        }, 200);
    }

    public function rechazar(Request $request, string $reverso, ServicioReversosPago $reversos): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);
        $modelo = $this->buscarReverso($reverso);
        /** @var Pago $pago */
        $pago = Pago::query()->findOrFail($modelo->pago_id);
        $usuario = $this->autorizar($request, Permisos::REVERSO_RECHAZAR, $pago->ambito());

        return $this->idempotente($request, 'pagos.reverso_rechazar', $d + ['reverso' => $reverso], function () use ($reversos, $modelo, $usuario, $d) {
            $r = $reversos->rechazar($modelo->uuid, $usuario, $d['motivo']);

            return [PresentadorPago::reverso($r), $r];
        }, 200);
    }

    private function buscarReverso(string $uuid): ReversoPago
    {
        return ReversoPago::query()->where('uuid', $uuid)->first() ?? throw ErrorPago::noEncontrado('Reverso');
    }
}
