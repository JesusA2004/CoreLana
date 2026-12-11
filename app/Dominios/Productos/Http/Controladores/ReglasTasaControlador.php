<?php

namespace App\Dominios\Productos\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Productos\Acciones\EliminarHijoVersion;
use App\Dominios\Productos\Acciones\GuardarReglaTasa;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Http\Recursos\ReglaTasaRecurso;
use App\Dominios\Productos\Http\Solicitudes\ReglaTasaSolicitud;
use App\Dominios\Productos\Modelos\ReglaTasa;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Permisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

final class ReglasTasaControlador extends Controller
{
    use AutorizaProductos;

    public function index(Request $request, VersionProducto $version): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::VERSION_VER);

        return ReglaTasaRecurso::collection($version->reglasTasa()->get());
    }

    public function store(ReglaTasaSolicitud $request, VersionProducto $version, GuardarReglaTasa $accion): JsonResponse
    {
        return (new ReglaTasaRecurso($accion->ejecutar($version, $this->datos($request))))->response()->setStatusCode(201);
    }

    public function update(ReglaTasaSolicitud $request, ReglaTasa $regla, GuardarReglaTasa $accion): ReglaTasaRecurso
    {
        /** @var VersionProducto $version */
        $version = VersionProducto::query()->findOrFail($regla->version_producto_id);

        return new ReglaTasaRecurso($accion->ejecutar($version, $this->datos($request), $regla));
    }

    public function destroy(Request $request, ReglaTasa $regla, EliminarHijoVersion $accion): Response
    {
        $this->autorizar($request, Permisos::VERSION_EDITAR_BORRADOR);
        $accion->ejecutar($regla);

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function datos(ReglaTasaSolicitud $request): array
    {
        $datos = $request->validated();
        $sucursales = $datos['sucursales'] ?? null;
        if (is_array($sucursales) && Sucursal::query()->whereIn('uuid', $sucursales)->count() !== count($sucursales)) {
            throw ErrorConfiguracionProducto::validacion(['sucursales' => ['Alguna sucursal no existe en la empresa.']]);
        }

        return $datos;
    }
}
