<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Dominios\Reportes\Modelos\DefinicionKpi;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\ServicioKpi;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Definiciones de KPI versionadas: consulta, borradores, publicación, retiro e instalación base. */
final class KpiControlador extends ControladorReportes
{
    public function index(Request $request): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::KPI_VER);
        $clave = $request->query('clave');

        return response()->json(['data' => DefinicionKpi::query()->when(is_string($clave), fn ($q) => $q->where('clave', $clave))
            ->orderBy('clave')->orderByDesc('version')->get()->map(fn (DefinicionKpi $k) => $k->aArreglo())->all()]);
    }

    public function show(Request $request, DefinicionKpi $kpi): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::KPI_VER);

        return response()->json(['data' => $kpi->aArreglo()]);
    }

    public function store(Request $request, ServicioKpi $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::KPI_GESTIONAR);
        /** @var array{clave: string, nombre: string, descripcion?: string|null, formula: string, parametros?: array<string, mixed>, vigente_desde: string} $d */
        $d = $request->validate([
            'clave' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'formula' => ['required', 'string', 'max:5000'],
            'parametros' => ['nullable', 'array'],
            'vigente_desde' => ['required', 'date_format:Y-m-d'],
        ]);

        return response()->json(['data' => $servicio->crear($d, $usuario)->aArreglo()], 201);
    }

    public function update(Request $request, DefinicionKpi $kpi, ServicioKpi $servicio): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::KPI_GESTIONAR);
        $d = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'formula' => ['sometimes', 'string', 'max:5000'],
            'parametros' => ['sometimes', 'array'],
            'vigente_desde' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        return response()->json(['data' => $servicio->actualizar($kpi, $d)->aArreglo()]);
    }

    public function publicar(Request $request, DefinicionKpi $kpi, ServicioKpi $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::KPI_PUBLICAR);

        return response()->json(['data' => $servicio->publicar($kpi, $usuario)->aArreglo()]);
    }

    public function retirar(Request $request, DefinicionKpi $kpi, ServicioKpi $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::KPI_PUBLICAR);
        $d = $request->validate(['vigente_hasta' => ['required', 'date_format:Y-m-d']]);
        /** @var CarbonImmutable $hasta */
        $hasta = CarbonImmutable::createFromFormat('!Y-m-d', $d['vigente_hasta']);

        return response()->json(['data' => $servicio->retirar($kpi, $usuario, $hasta)->aArreglo()]);
    }

    public function instalarBase(Request $request, ServicioKpi $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::KPI_PUBLICAR);

        return response()->json(['data' => ['instaladas' => $servicio->instalarBase($usuario)]]);
    }
}
