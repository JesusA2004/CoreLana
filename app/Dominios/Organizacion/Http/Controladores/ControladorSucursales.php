<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Dominios\Organizacion\Acciones\CambiarEstadoUnidad;
use App\Dominios\Organizacion\Acciones\GuardarSucursal;
use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Http\Recursos\RecursoSucursal;
use App\Dominios\Organizacion\Http\Solicitudes\SolicitudSucursal;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Dominios\Organizacion\Servicios\AmbitosOrganizacion;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Dominios\Organizacion\Servicios\ServicioGeocercas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

final class ControladorSucursales extends ControladorBase
{
    private const RELACIONES = ['region', 'zona', 'responsable'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $alcance = $this->alcance($request, 'organizacion.sucursal.ver');
        $consulta = Sucursal::query()->with(self::RELACIONES)->orderBy('id');
        FiltroAlcance::aplicarSucursales($consulta, $alcance);

        foreach (['region' => [Region::class, 'region_id'], 'zona' => [Zona::class, 'zona_id']] as $filtro => [$clase, $columna]) {
            if ($request->filled($filtro)) {
                $consulta->whereIn($columna, $clase::query()->where('uuid', $request->string($filtro)->toString())->select('id'));
            }
        }

        if ($request->filled('estado')) {
            $consulta->where('estado', $request->string('estado')->toString());
        }

        return RecursoSucursal::collection($consulta->cursorPaginate($this->porPagina($request)));
    }

    public function cercanas(Request $request, ServicioGeocercas $geo): AnonymousResourceCollection
    {
        $datos = $request->validate([
            'latitud' => ['required', 'numeric', 'between:-90,90'],
            'longitud' => ['required', 'numeric', 'between:-180,180'],
            'radio_metros' => ['required', 'numeric', 'gt:0', 'max:200000'],
        ]);
        $alcance = $this->alcance($request, 'organizacion.sucursal.ver');

        $sucursales = $geo->sucursalesCercanas((float) $datos['latitud'], (float) $datos['longitud'], (float) $datos['radio_metros'])
            ->filter(fn (Sucursal $s) => $alcance->total || $this->autorizador->puede($this->usuario($request), 'organizacion.sucursal.ver', AmbitosOrganizacion::de($s)))
            ->values();
        $sucursales->load(self::RELACIONES);

        return RecursoSucursal::collection($sucursales);
    }

    public function store(SolicitudSucursal $solicitud, GuardarSucursal $accion): JsonResponse
    {
        /** @var Region|null $region */
        $region = $this->buscarOpcional(Region::class, $solicitud->input('region'));
        /** @var Zona|null $zona */
        $zona = $this->buscarOpcional(Zona::class, $solicitud->input('zona'));
        $this->autorizar($solicitud, 'organizacion.sucursal.crear', AmbitosOrganizacion::padre($this->contexto->idRequerido(), $region, $zona));

        $datos = $solicitud->datos() + ['responsable_usuario_id' => $this->idUsuario($solicitud->input('responsable'))];
        $sucursal = $this->ejecutar(fn () => $accion->ejecutar(null, $datos, $region, $zona));

        return (new RecursoSucursal($sucursal->load(self::RELACIONES)))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $sucursal): RecursoSucursal
    {
        $modelo = $this->buscar(Sucursal::class, $sucursal, self::RELACIONES);
        $this->autorizar($request, 'organizacion.sucursal.ver', AmbitosOrganizacion::de($modelo));

        return new RecursoSucursal($modelo);
    }

    public function update(SolicitudSucursal $solicitud, string $sucursal, GuardarSucursal $accion): RecursoSucursal
    {
        $modelo = $this->buscar(Sucursal::class, $sucursal);
        $this->autorizar($solicitud, 'organizacion.sucursal.editar', AmbitosOrganizacion::de($modelo));

        $datos = $solicitud->datos();
        $mover = $solicitud->has('region') || $solicitud->has('zona');
        $region = $zona = null;

        if ($mover) {
            /** @var Region|null $region */
            $region = $this->buscarOpcional(Region::class, $solicitud->input('region'));
            /** @var Zona|null $zona */
            $zona = $this->buscarOpcional(Zona::class, $solicitud->input('zona'));
            // Mover requiere autoridad también en el destino.
            $this->autorizar($solicitud, 'organizacion.sucursal.editar', AmbitosOrganizacion::padre($this->contexto->idRequerido(), $region, $zona));
        }

        if ($solicitud->has('responsable')) {
            $this->autorizar($solicitud, 'organizacion.sucursal.asignar_responsable', AmbitosOrganizacion::de($modelo));
            $datos['responsable_usuario_id'] = $this->idUsuario($solicitud->input('responsable'));
        }

        $resultado = $this->ejecutar(fn () => $accion->ejecutar($modelo, $datos, $region, $zona, $mover));

        return new RecursoSucursal($resultado->load(self::RELACIONES));
    }

    public function estado(Request $request, string $sucursal, CambiarEstadoUnidad $accion): RecursoSucursal
    {
        $datos = $request->validate(['estado' => ['required', Rule::enum(EstadoUnidad::class)], 'motivo' => ['nullable', 'string', 'max:300']]);
        $modelo = $this->buscar(Sucursal::class, $sucursal);
        $this->autorizar($request, 'organizacion.sucursal.desactivar', AmbitosOrganizacion::de($modelo));

        /** @var Sucursal $resultado */
        $resultado = $accion->ejecutar($modelo, EstadoUnidad::from($datos['estado']), $datos['motivo'] ?? null);

        return new RecursoSucursal($resultado->load(self::RELACIONES));
    }
}
