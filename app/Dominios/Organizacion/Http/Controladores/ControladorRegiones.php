<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Dominios\Organizacion\Acciones\ActualizarUnidad;
use App\Dominios\Organizacion\Acciones\CambiarEstadoUnidad;
use App\Dominios\Organizacion\Acciones\CrearRegion;
use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Http\Recursos\RecursoRegion;
use App\Dominios\Organizacion\Http\Solicitudes\SolicitudRegion;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Servicios\AmbitosOrganizacion;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

final class ControladorRegiones extends ControladorBase
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $alcance = $this->alcance($request, 'organizacion.region.ver');
        $consulta = Region::query()->with('responsable')->orderBy('id');
        FiltroAlcance::aplicarRegiones($consulta, $alcance);

        if ($request->filled('estado')) {
            $consulta->where('estado', $request->string('estado')->toString());
        }

        return RecursoRegion::collection($consulta->cursorPaginate($this->porPagina($request)));
    }

    public function store(SolicitudRegion $solicitud, CrearRegion $accion): JsonResponse
    {
        $this->autorizar($solicitud, 'organizacion.region.crear', AmbitoOperacion::empresa($this->contexto->idRequerido()));

        $region = $accion->ejecutar([
            'clave' => $solicitud->string('clave')->toString(),
            'nombre' => $solicitud->string('nombre')->toString(),
            'responsable_usuario_id' => $this->idUsuario($solicitud->input('responsable')),
        ]);

        return (new RecursoRegion($region->load('responsable')))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $region): RecursoRegion
    {
        $modelo = $this->buscar(Region::class, $region, ['responsable']);
        $this->autorizar($request, 'organizacion.region.ver', AmbitosOrganizacion::de($modelo));

        return new RecursoRegion($modelo);
    }

    public function update(SolicitudRegion $solicitud, string $region, ActualizarUnidad $accion): RecursoRegion
    {
        $modelo = $this->buscar(Region::class, $region);
        $this->autorizar($solicitud, 'organizacion.region.editar', AmbitosOrganizacion::de($modelo));

        $datos = $solicitud->safe()->only(['clave', 'nombre']);

        if ($solicitud->has('responsable')) {
            $datos['responsable_usuario_id'] = $this->idUsuario($solicitud->input('responsable'));
        }

        $accion->ejecutar($modelo, $datos);

        return new RecursoRegion($modelo->load('responsable'));
    }

    public function estado(Request $request, string $region, CambiarEstadoUnidad $accion): RecursoRegion
    {
        $datos = $request->validate(['estado' => ['required', Rule::enum(EstadoUnidad::class)], 'motivo' => ['nullable', 'string', 'max:300']]);
        $modelo = $this->buscar(Region::class, $region);
        $this->autorizar($request, 'organizacion.region.desactivar', AmbitosOrganizacion::de($modelo));

        /** @var Region $resultado */
        $resultado = $accion->ejecutar($modelo, EstadoUnidad::from($datos['estado']), $datos['motivo'] ?? null);

        return new RecursoRegion($resultado->load('responsable'));
    }
}
