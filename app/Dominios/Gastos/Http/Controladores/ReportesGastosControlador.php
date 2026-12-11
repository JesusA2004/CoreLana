<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Controladores;

use App\Dominios\Gastos\Permisos;
use App\Dominios\Gastos\Servicios\ConsultasGastos;
use App\Dominios\Gastos\Servicios\GeneradorRelacionGastos;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Reportes de gastos: resumen por sucursal/categoría/clasificación, KPI (OPEX/EBITDA), vista previa
 * de la exportación compatible Lendus (el archivo .xlsx lo genera Reportes con ConsultasGastos::filasLendus)
 * y relación de gastos en PDF. Todo se limita al alcance organizacional del usuario.
 */
final class ReportesGastosControlador extends ControladorGastos
{
    public function resumen(Request $request, ConsultasGastos $consultas): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::REPORTE_VER);
        [$desde, $hasta, $sucursales] = $this->filtros($request, $usuario, Permisos::REPORTE_VER);
        $agrupar = array_values(array_intersect(explode(',', (string) $request->query('agrupar', 'clasificacion')), ['sucursal', 'categoria', 'clasificacion']));

        return response()->json(['data' => [
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'kpi' => $consultas->totalesKpi($desde, $hasta, $sucursales),
            'grupos' => $consultas->resumen($desde, $hasta, $agrupar, $sucursales, ! $request->boolean('incluir_no_aplicados')),
        ]]);
    }

    public function exportacionLendus(Request $request, ConsultasGastos $consultas): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::GASTO_EXPORTAR);
        [$desde, $hasta, $sucursales] = $this->filtros($request, $usuario, Permisos::GASTO_EXPORTAR);
        $limite = min(max((int) $request->query('limite', 500), 1), 2000);

        $filas = [];
        foreach ($consultas->filasLendus($desde, $hasta, $sucursales) as $fila) {
            $filas[] = $fila;
            if (count($filas) >= $limite) {
                break;
            }
        }
        DB::transaction(fn () => app(Auditoria::class)->registrar('gastos.exportacion_lendus.consultar', null, null, null, [
            'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'filas' => count($filas),
        ]));

        return response()->json(['data' => [
            'hoja' => 'Gastos',
            'titulo' => $consultas->encabezadoLendus($desde, $hasta, $sucursales),
            'encabezados' => array_merge(ConsultasGastos::ENCABEZADOS_LENDUS, ConsultasGastos::ENCABEZADOS_EXTRA),
            'filas' => $filas,
            'truncado' => count($filas) >= $limite,
        ]]);
    }

    public function relacionPdf(Request $request, GeneradorRelacionGastos $generador): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::REPORTE_EXPORTAR);
        [$desde, $hasta, $sucursales] = $this->filtros($request, $usuario, Permisos::REPORTE_EXPORTAR);
        $documento = DB::transaction(fn () => $generador->generar($desde, $hasta, $sucursales, $usuario));

        return response()->json(['data' => [
            'uuid' => $documento->uuid,
            'tipo' => $documento->tipo,
            'hash_sha256' => $documento->hash_sha256,
            'tamano_bytes' => $documento->tamano_bytes,
        ]], 201);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: list<int>|null}
     */
    private function filtros(Request $request, User $usuario, string $permiso): array
    {
        $f = $request->validate([
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'sucursales' => ['nullable', 'array', 'max:500'],
            'sucursales.*' => ['uuid'],
        ]);
        $visibles = $this->sucursalesVisibles($usuario, $permiso);
        $pedidas = isset($f['sucursales']) ? array_values(array_map('intval', Sucursal::query()->whereIn('uuid', $f['sucursales'])->pluck('id')->all())) : null;
        $sucursales = match (true) {
            $pedidas === null => $visibles,
            $visibles === null => $pedidas,
            default => array_values(array_intersect($pedidas, $visibles)),
        };

        /** @var CarbonImmutable $desde */
        $desde = CarbonImmutable::createFromFormat('!Y-m-d', $f['desde']);
        /** @var CarbonImmutable $hasta */
        $hasta = CarbonImmutable::createFromFormat('!Y-m-d', $f['hasta']);

        return [$desde, $hasta, $sucursales];
    }
}
