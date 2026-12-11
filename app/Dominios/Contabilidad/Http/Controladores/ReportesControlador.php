<?php

namespace App\Dominios\Contabilidad\Http\Controladores;

use App\Dominios\Contabilidad\Modelos\PeriodoContable;
use App\Dominios\Contabilidad\Permisos;
use App\Dominios\Contabilidad\Servicios\ConciliacionContable;
use App\Dominios\Contabilidad\Servicios\ReportesContables;
use App\Nucleo\Auditoria\Auditoria;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reportes interactivos (síncronos, acotados). Los reportes masivos van por el dominio
 * Cortes y reportes (cola 'reportes', conexión réplica) usando ReportesContables con
 * conexión inyectada.
 */
final class ReportesControlador extends ControladorContable
{
    public function balanza(Request $request, ReportesContables $reportes): JsonResponse
    {
        $this->autorizar($request, Permisos::BALANZA_VER);
        [$desde, $hasta, $moneda] = $this->rango($request);

        return response()->json(['data' => $reportes->balanza($desde, $hasta, $moneda, $request->boolean('solo_con_movimiento'))]);
    }

    public function exportarBalanza(Request $request, ReportesContables $reportes, Auditoria $auditoria): StreamedResponse
    {
        $this->autorizar($request, Permisos::BALANZA_EXPORTAR);
        [$desde, $hasta, $moneda] = $this->rango($request);
        $balanza = $reportes->balanza($desde, $hasta, $moneda);
        $auditoria->registrar('contabilidad.balanza.exportar', null, null, null, ['desde' => $balanza['desde'], 'hasta' => $balanza['hasta']]);

        $archivo = "balanza_{$balanza['desde']}_{$balanza['hasta']}.csv";

        return response()->streamDownload(function () use ($balanza) {
            $salida = fopen('php://output', 'w');
            if ($salida === false) {
                return;
            }
            fputcsv($salida, ['codigo', 'nombre', 'nivel', 'naturaleza', 'saldo_inicial', 'cargos', 'abonos', 'saldo_final'], escape: '');
            foreach ($balanza['cuentas'] as $c) {
                fputcsv($salida, [$c['codigo'], $c['nombre'], $c['nivel'], $c['naturaleza'], $c['saldo_inicial'], $c['cargos'], $c['abonos'], $c['saldo_final']], escape: '');
            }
            fputcsv($salida, ['TOTALES', '', '', '', '', $balanza['totales']['cargos'], $balanza['totales']['abonos'], ''], escape: '');
            fclose($salida);
        }, $archivo, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function mayor(Request $request, ReportesContables $reportes): JsonResponse
    {
        $this->autorizar($request, Permisos::MAYOR_VER);
        $request->validate(['cuenta' => ['required', 'string', 'max:40']]);
        [$desde, $hasta, $moneda] = $this->rango($request);

        return response()->json(['data' => $reportes->libroMayor($request->string('cuenta')->toString(), $desde, $hasta, $moneda)]);
    }

    public function diario(Request $request, ReportesContables $reportes): JsonResponse
    {
        $this->autorizar($request, Permisos::DIARIO_VER);
        [$desde, $hasta] = $this->rango($request);

        return response()->json(['data' => $reportes->libroDiario($desde, $hasta)]);
    }

    public function estadoResultados(Request $request, ReportesContables $reportes): JsonResponse
    {
        $this->autorizar($request, Permisos::ESTADOS_FINANCIEROS_VER);
        [$desde, $hasta] = $this->rango($request);

        return response()->json(['data' => $reportes->estadoResultados($desde, $hasta)]);
    }

    public function balanceGeneral(Request $request, ReportesContables $reportes): JsonResponse
    {
        $this->autorizar($request, Permisos::ESTADOS_FINANCIEROS_VER);
        $datos = $request->validate(['fecha' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => $reportes->balanceGeneral(CarbonImmutable::parse($datos['fecha']))]);
    }

    public function saldoAuxiliar(Request $request, ConciliacionContable $conciliacion): JsonResponse
    {
        $this->autorizar($request, Permisos::CONCILIACION_VER);
        $datos = $request->validate([
            'cuenta' => ['required', 'string', 'max:40'],
            'tercero_tipo' => ['required', 'string', 'max:40'],
            'tercero_uuid' => ['required', 'uuid'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $saldo = $conciliacion->saldoAuxiliar(
            $datos['cuenta'],
            $datos['tercero_tipo'],
            null,
            $datos['tercero_uuid'],
            isset($datos['hasta']) ? CarbonImmutable::parse($datos['hasta']) : null,
        );

        return response()->json(['data' => ['cuenta' => $datos['cuenta'], 'saldo' => (string) $saldo]]);
    }

    /**
     * Rango por periodo (periodo=uuid) o por fechas (desde/hasta).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string|null}
     */
    private function rango(Request $request): array
    {
        $datos = $request->validate([
            'periodo' => ['nullable', 'uuid', 'required_without_all:desde,hasta'],
            'desde' => ['nullable', 'date_format:Y-m-d', 'required_without:periodo'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'required_without:periodo', 'after_or_equal:desde'],
            'moneda' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
        ]);

        if (isset($datos['periodo'])) {
            $periodo = PeriodoContable::query()->where('uuid', $datos['periodo'])->firstOrFail();

            return [$periodo->fecha_inicio, $periodo->fecha_fin, $datos['moneda'] ?? null];
        }

        return [CarbonImmutable::parse($datos['desde']), CarbonImmutable::parse($datos['hasta']), $datos['moneda'] ?? null];
    }
}
