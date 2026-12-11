<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Dominios\Organizacion\Acciones\GuardarTipoNodo;
use App\Dominios\Organizacion\Http\Recursos\RecursoTipoNodo;
use App\Dominios\Organizacion\Http\Solicitudes\SolicitudTipoNodo;
use App\Dominios\Organizacion\Modelos\TipoNodo;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ControladorTiposNodo extends ControladorBase
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, 'organizacion.tipo_nodo.ver');

        return RecursoTipoNodo::collection(TipoNodo::query()->orderBy('id')->cursorPaginate($this->porPagina($request)));
    }

    public function store(SolicitudTipoNodo $solicitud, GuardarTipoNodo $accion): JsonResponse
    {
        $this->autorizar($solicitud, 'organizacion.tipo_nodo.crear', AmbitoOperacion::empresa($this->contexto->idRequerido()));

        return (new RecursoTipoNodo($accion->ejecutar(null, $solicitud->validated())))->response()->setStatusCode(201);
    }

    public function update(SolicitudTipoNodo $solicitud, string $tipoNodo, GuardarTipoNodo $accion): RecursoTipoNodo
    {
        $modelo = $this->buscar(TipoNodo::class, $tipoNodo);
        $permiso = $solicitud->has('activo') && ! $solicitud->boolean('activo') ? 'organizacion.tipo_nodo.desactivar' : 'organizacion.tipo_nodo.editar';
        $this->autorizar($solicitud, $permiso, AmbitoOperacion::empresa($this->contexto->idRequerido()));

        return new RecursoTipoNodo($accion->ejecutar($modelo, $solicitud->validated()));
    }
}
