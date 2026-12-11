<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Dominios\Organizacion\Acciones\ActualizarUnidad;
use App\Dominios\Organizacion\Acciones\CambiarEstadoUnidad;
use App\Dominios\Organizacion\Acciones\CrearZona;
use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Http\Recursos\RecursoZona;
use App\Dominios\Organizacion\Http\Solicitudes\SolicitudZona;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Dominios\Organizacion\Servicios\AmbitosOrganizacion;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

final class ControladorZonas extends ControladorBase
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $alcance = $this->alcance($request, 'organizacion.zona.ver');
        $consulta = Zona::query()->with(['region', 'responsable'])->orderBy('id');
        FiltroAlcance::aplicarZonas($consulta, $alcance);

        if ($request->filled('region')) {
            $consulta->whereIn('region_id', Region::query()->where('uuid', $request->string('region')->toString())->select('id'));
        }

        return RecursoZona::collection($consulta->cursorPaginate($this->porPagina($request)));
    }

    public function store(SolicitudZona $solicitud, CrearZona $accion): JsonResponse
    {
        /** @var Region|null $region */
        $region = $this->buscarOpcional(Region::class, $solicitud->input('region'));
        $this->autorizar($solicitud, 'organizacion.zona.crear', AmbitosOrganizacion::padre($this->contexto->idRequerido(), $region));

        $zona = $accion->ejecutar([
            'clave' => $solicitud->string('clave')->toString(),
            'nombre' => $solicitud->string('nombre')->toString(),
            'responsable_usuario_id' => $this->idUsuario($solicitud->input('responsable')),
        ], $region);

        return (new RecursoZona($zona->load(['region', 'responsable'])))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $zona): RecursoZona
    {
        $modelo = $this->buscar(Zona::class, $zona, ['region', 'responsable']);
        $this->autorizar($request, 'organizacion.zona.ver', AmbitosOrganizacion::de($modelo));

        return new RecursoZona($modelo);
    }

    public function update(SolicitudZona $solicitud, string $zona, ActualizarUnidad $accion): RecursoZona
    {
        $modelo = $this->buscar(Zona::class, $zona);
        $this->autorizar($solicitud, 'organizacion.zona.editar', AmbitosOrganizacion::de($modelo));

        $datos = $solicitud->safe()->only(['clave', 'nombre']);

        if ($solicitud->has('responsable')) {
            $datos['responsable_usuario_id'] = $this->idUsuario($solicitud->input('responsable'));
        }

        $accion->ejecutar($modelo, $datos);

        return new RecursoZona($modelo->load(['region', 'responsable']));
    }

    public function estado(Request $request, string $zona, CambiarEstadoUnidad $accion): RecursoZona
    {
        $datos = $request->validate(['estado' => ['required', Rule::enum(EstadoUnidad::class)], 'motivo' => ['nullable', 'string', 'max:300']]);
        $modelo = $this->buscar(Zona::class, $zona);
        $this->autorizar($request, 'organizacion.zona.desactivar', AmbitosOrganizacion::de($modelo));

        /** @var Zona $resultado */
        $resultado = $accion->ejecutar($modelo, EstadoUnidad::from($datos['estado']), $datos['motivo'] ?? null);

        return new RecursoZona($resultado->load(['region', 'responsable']));
    }
}
