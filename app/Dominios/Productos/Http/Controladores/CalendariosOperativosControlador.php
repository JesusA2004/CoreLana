<?php

namespace App\Dominios\Productos\Http\Controladores;

use App\Dominios\Productos\Acciones\GestionarDiaInhabil;
use App\Dominios\Productos\Acciones\GuardarCalendarioOperativo;
use App\Dominios\Productos\Http\Recursos\CalendarioRecurso;
use App\Dominios\Productos\Http\Recursos\DiaInhabilRecurso;
use App\Dominios\Productos\Http\Solicitudes\CalendarioSolicitud;
use App\Dominios\Productos\Http\Solicitudes\DiaInhabilSolicitud;
use App\Dominios\Productos\Modelos\CalendarioOperativo;
use App\Dominios\Productos\Modelos\DiaInhabil;
use App\Dominios\Productos\Permisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

final class CalendariosOperativosControlador extends Controller
{
    use AutorizaProductos;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::CALENDARIO_VER);

        return CalendarioRecurso::collection(
            CalendarioOperativo::query()->with('sucursal')->orderBy('uuid')->cursorPaginate($this->porPagina($request))
        );
    }

    public function store(CalendarioSolicitud $request, GuardarCalendarioOperativo $accion): JsonResponse
    {
        $calendario = $accion->ejecutar($this->datos($request));

        return (new CalendarioRecurso($calendario->load('sucursal')))->response()->setStatusCode(201);
    }

    public function show(Request $request, CalendarioOperativo $calendario): CalendarioRecurso
    {
        $this->autorizar($request, Permisos::CALENDARIO_VER);

        return new CalendarioRecurso($calendario->load('sucursal'));
    }

    public function update(CalendarioSolicitud $request, CalendarioOperativo $calendario, GuardarCalendarioOperativo $accion): CalendarioRecurso
    {
        return new CalendarioRecurso($accion->ejecutar($this->datos($request), $calendario)->load('sucursal'));
    }

    public function indexDias(Request $request, CalendarioOperativo $calendario): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::CALENDARIO_VER);
        $filtros = $request->validate([
            'desde' => ['sometimes', 'date_format:Y-m-d'],
            'hasta' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        return DiaInhabilRecurso::collection(
            $calendario->diasInhabiles()
                ->when($filtros['desde'] ?? null, fn ($q, $d) => $q->where('fecha', '>=', $d))
                ->when($filtros['hasta'] ?? null, fn ($q, $h) => $q->where('fecha', '<=', $h))
                ->cursorPaginate($this->porPagina($request))
        );
    }

    public function storeDia(DiaInhabilSolicitud $request, CalendarioOperativo $calendario, GestionarDiaInhabil $accion): JsonResponse
    {
        /** @var array{fecha: string, descripcion: string} $datos */
        $datos = $request->validated();

        return (new DiaInhabilRecurso($accion->agregar($calendario, $datos['fecha'], $datos['descripcion'])))->response()->setStatusCode(201);
    }

    public function destroyDia(Request $request, DiaInhabil $dia, GestionarDiaInhabil $accion): Response
    {
        $this->autorizar($request, Permisos::CALENDARIO_GESTIONAR);
        $accion->eliminar($dia);

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function datos(CalendarioSolicitud $request): array
    {
        $datos = $request->validated();
        if (array_key_exists('sucursal', $datos)) {
            $datos['sucursal_id'] = $this->idSucursal($datos['sucursal']);
            unset($datos['sucursal']);
        }

        return $datos;
    }
}
