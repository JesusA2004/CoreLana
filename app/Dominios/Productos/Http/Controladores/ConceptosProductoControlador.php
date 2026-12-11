<?php

namespace App\Dominios\Productos\Http\Controladores;

use App\Dominios\Productos\Acciones\EliminarHijoVersion;
use App\Dominios\Productos\Acciones\GuardarConceptoProducto;
use App\Dominios\Productos\Http\Recursos\ConceptoRecurso;
use App\Dominios\Productos\Http\Solicitudes\ConceptoSolicitud;
use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\ConceptoConfigurable;
use App\Dominios\Productos\Modelos\SeguroProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Permisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * Cargos y seguros (conceptos configurables) de una versión.
 */
final class ConceptosProductoControlador extends Controller
{
    use AutorizaProductos;

    public function indexCargos(Request $request, VersionProducto $version): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::VERSION_VER);

        return ConceptoRecurso::collection($version->cargos()->get());
    }

    public function indexSeguros(Request $request, VersionProducto $version): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::VERSION_VER);

        return ConceptoRecurso::collection($version->seguros()->get());
    }

    public function storeCargo(ConceptoSolicitud $request, VersionProducto $version, GuardarConceptoProducto $accion): JsonResponse
    {
        return $this->crear($request, $version, new CargoProducto, $accion);
    }

    public function storeSeguro(ConceptoSolicitud $request, VersionProducto $version, GuardarConceptoProducto $accion): JsonResponse
    {
        return $this->crear($request, $version, new SeguroProducto, $accion);
    }

    public function updateCargo(ConceptoSolicitud $request, CargoProducto $cargo, GuardarConceptoProducto $accion): ConceptoRecurso
    {
        return $this->modificar($request, $cargo, $accion);
    }

    public function updateSeguro(ConceptoSolicitud $request, SeguroProducto $seguro, GuardarConceptoProducto $accion): ConceptoRecurso
    {
        return $this->modificar($request, $seguro, $accion);
    }

    public function destroyCargo(Request $request, CargoProducto $cargo, EliminarHijoVersion $accion): Response
    {
        $this->autorizar($request, Permisos::VERSION_EDITAR_BORRADOR);
        $accion->ejecutar($cargo);

        return response()->noContent();
    }

    public function destroySeguro(Request $request, SeguroProducto $seguro, EliminarHijoVersion $accion): Response
    {
        $this->autorizar($request, Permisos::VERSION_EDITAR_BORRADOR);
        $accion->ejecutar($seguro);

        return response()->noContent();
    }

    private function crear(ConceptoSolicitud $request, VersionProducto $version, ConceptoConfigurable $nuevo, GuardarConceptoProducto $accion): JsonResponse
    {
        return (new ConceptoRecurso($accion->ejecutar($version, $nuevo, $request->validated())))->response()->setStatusCode(201);
    }

    private function modificar(ConceptoSolicitud $request, ConceptoConfigurable $concepto, GuardarConceptoProducto $accion): ConceptoRecurso
    {
        /** @var VersionProducto $version */
        $version = VersionProducto::query()->findOrFail($concepto->version_producto_id);

        return new ConceptoRecurso($accion->ejecutar($version, $concepto, $request->validated()));
    }
}
