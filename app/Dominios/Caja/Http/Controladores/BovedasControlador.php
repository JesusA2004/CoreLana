<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Enums\TipoCaja;
use App\Dominios\Caja\Http\Recursos\PresentadorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bóvedas (cajas tipo boveda): saldo derivado de movimientos de su sesión vigente y alerta de
 * límite de resguardo (limite_efectivo).
 */
final class BovedasControlador extends ControladorCaja
{
    public function index(Request $request, ServicioCaja $servicio): JsonResponse
    {
        $usuario = $this->usuario($request);
        $bovedas = Caja::query()->where('tipo', TipoCaja::Boveda->value)->orderBy('codigo')->get()
            ->filter(fn (Caja $c) => $this->autorizador->puede($usuario, Permisos::BOVEDA_VER, $c->ambito()));
        if ($bovedas->isEmpty()) {
            $this->autorizar($request, Permisos::BOVEDA_VER);
        }

        return response()->json(['data' => $bovedas->map(fn (Caja $c) => self::conSaldo($c, $servicio))->values()->all()]);
    }

    public function exportar(Request $request, ServicioCaja $servicio): StreamedResponse
    {
        $this->autorizar($request, Permisos::BOVEDA_EXPORTAR);
        $bovedas = Caja::query()->where('tipo', TipoCaja::Boveda->value)->orderBy('codigo')->get();

        return response()->streamDownload(function () use ($bovedas, $servicio) {
            $salida = fopen('php://output', 'wb');
            if ($salida === false) {
                return;
            }
            fputcsv($salida, ['codigo', 'nombre', 'estado', 'saldo_efectivo', 'limite_resguardo', 'excede_limite', 'encargado_uuid'], ',', '"', '');
            foreach ($bovedas as $c) {
                $d = self::conSaldo($c, $servicio);
                fputcsv($salida, [$d['codigo'], $d['nombre'], $d['estado'], $d['saldo_efectivo'], $d['limite_efectivo'], $d['excede_limite'] ? 'si' : 'no', $d['encargado_uuid']], ',', '"', '');
            }
            fclose($salida);
        }, 'bovedas.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function conSaldo(Caja $caja, ServicioCaja $servicio): array
    {
        $sesion = $caja->sesion_vigente_id !== null ? SesionCaja::query()->find($caja->sesion_vigente_id) : null;
        $saldo = $sesion !== null ? $servicio->saldoEfectivo($sesion) : null;

        return PresentadorCaja::caja($caja) + [
            'saldo_efectivo' => $saldo !== null ? (string) $saldo : null,
            'excede_limite' => $saldo !== null && $caja->limite_efectivo !== null && $saldo->isGreaterThan($caja->limite_efectivo),
        ];
    }
}
