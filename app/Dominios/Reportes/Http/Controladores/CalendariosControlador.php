<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Dominios\Reportes\Datos\ConfiguracionCalendario;
use App\Dominios\Reportes\Enums\TipoCalendarioReporte;
use App\Dominios\Reportes\Modelos\CalendarioReporte;
use App\Dominios\Reportes\Modelos\PeriodoReporte;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\GeneradorPeriodos;
use App\Dominios\Reportes\Servicios\ServicioCalendarios;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Calendarios de periodos de reporte: alta, configuración, vista previa, generación y cierre de periodos. */
final class CalendariosControlador extends ControladorReportes
{
    public function index(Request $request): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::CALENDARIO_VER);

        return response()->json(['data' => CalendarioReporte::query()->orderBy('clave')->get()->map(fn (CalendarioReporte $c) => $this->arreglo($c))->all()]);
    }

    public function store(Request $request, ServicioCalendarios $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::CALENDARIO_GESTIONAR);
        $datos = $request->validate($this->reglas(true));
        $calendario = $servicio->crear($datos, $usuario);

        return response()->json(['data' => $this->arreglo($calendario)], 201);
    }

    public function update(Request $request, CalendarioReporte $calendario, ServicioCalendarios $servicio): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::CALENDARIO_GESTIONAR);
        $datos = $request->validate($this->reglas(false));

        return response()->json(['data' => $this->arreglo($servicio->actualizar($calendario, $datos))]);
    }

    public function vistaPrevia(Request $request, GeneradorPeriodos $generador): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::CALENDARIO_VER);
        $d = $request->validate([
            'tipo' => ['required', Rule::in(TipoCalendarioReporte::valores())],
            'dia_inicio_semana' => ['nullable', 'integer', 'between:1,7'],
            'fecha_ancla' => ['nullable', 'date_format:Y-m-d', 'required_if:tipo,mes_operativo_4_semanas'],
            'periodo_semana_extra' => ['nullable', 'integer', 'between:1,13'],
            'anio' => ['required', 'integer', 'between:2000,2100'],
        ]);
        $ancla = isset($d['fecha_ancla']) ? explode('-', (string) $d['fecha_ancla']) : ['2000', '01', '01'];
        $config = new ConfiguracionCalendario(TipoCalendarioReporte::from($d['tipo']), (int) ($d['dia_inicio_semana'] ?? 1), (int) $ancla[1], (int) $ancla[2], (int) ($d['periodo_semana_extra'] ?? 13));

        return response()->json(['data' => $generador->generar($config, (int) $d['anio'])]);
    }

    public function generar(Request $request, CalendarioReporte $calendario, ServicioCalendarios $servicio): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::CALENDARIO_GESTIONAR);
        $d = $request->validate(['anio' => ['required', 'integer', 'between:2000,2100']]);
        $periodos = $servicio->generar($calendario, (int) $d['anio']);

        return response()->json(['data' => array_map(fn (PeriodoReporte $p) => $p->aArreglo(), $periodos)], 201);
    }

    public function periodos(Request $request, CalendarioReporte $calendario): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::CALENDARIO_VER);
        $anio = $request->integer('anio') ?: null;

        return response()->json(['data' => $calendario->periodos()->when($anio, fn ($q) => $q->where('anio', $anio))
            ->orderBy('desde')->limit(400)->get()->map(fn (PeriodoReporte $p) => $p->aArreglo())->all()]);
    }

    public function cerrarPeriodo(Request $request, CalendarioReporte $calendario, string $clave, ServicioCalendarios $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::PERIODO_CERRAR);
        /** @var PeriodoReporte $periodo */
        $periodo = $calendario->periodos()->where('clave', $clave)->firstOrFail();

        return response()->json(['data' => $servicio->cerrarPeriodo($periodo, $usuario)->aArreglo()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function reglas(bool $alta): array
    {
        $req = $alta ? 'required' : 'sometimes';

        return [
            'clave' => [$req, 'string', 'max:40', 'regex:/^[a-z0-9_\-]+$/'],
            'nombre' => [$req, 'string', 'max:120'],
            'tipo' => [$req, Rule::in(TipoCalendarioReporte::valores())],
            'dia_inicio_semana' => ['sometimes', 'integer', 'between:1,7'],
            'fecha_ancla' => ['nullable', 'date_format:Y-m-d', $alta ? 'required_if:tipo,mes_operativo_4_semanas' : 'sometimes'],
            'periodo_semana_extra' => ['sometimes', 'integer', 'between:1,13'],
            'es_principal' => ['sometimes', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
            'nombres_periodos' => ['nullable', 'array', 'max:60'],
            'nombres_periodos.*' => ['string', 'max:120'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function arreglo(CalendarioReporte $c): array
    {
        return [
            'uuid' => $c->uuid, 'clave' => $c->clave, 'nombre' => $c->nombre, 'tipo' => $c->tipo->value,
            'dia_inicio_semana' => $c->dia_inicio_semana, 'fecha_ancla' => $c->fecha_ancla?->toDateString(),
            'periodo_semana_extra' => $c->periodo_semana_extra, 'es_principal' => $c->es_principal, 'activo' => $c->activo,
            'nombres_periodos' => $c->nombres_periodos,
        ];
    }
}
