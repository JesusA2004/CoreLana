<?php

namespace App\Dominios\Productos\Http\Controladores;

use App\Dominios\Productos\Acciones\ActualizarProducto;
use App\Dominios\Productos\Acciones\CambiarEstadoProducto;
use App\Dominios\Productos\Acciones\CrearProducto;
use App\Dominios\Productos\Acciones\SimularCredito;
use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Http\Recursos\ProductoRecurso;
use App\Dominios\Productos\Http\Solicitudes\ProductoSolicitud;
use App\Dominios\Productos\Http\Solicitudes\SimularSolicitud;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Permisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

final class ProductosControlador extends Controller
{
    use AutorizaProductos;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::PRODUCTO_VER);
        $filtros = $request->validate([
            'estado' => ['sometimes', Rule::enum(EstadoProducto::class)],
            'tipo' => ['sometimes', 'string', 'max:20'],
            'buscar' => ['sometimes', 'string', 'max:100'],
        ]);

        $productos = ProductoCrediticio::query()
            ->with('versionVigente')
            ->when($filtros['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->when($filtros['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))
            ->when($filtros['buscar'] ?? null, fn ($q, $b) => $q->where(fn ($w) => $w->where('nombre', 'ilike', "%{$b}%")->orWhere('clave', 'ilike', "%{$b}%")))
            ->orderBy('uuid')
            ->cursorPaginate($this->porPagina($request));

        return ProductoRecurso::collection($productos);
    }

    public function store(ProductoSolicitud $request, CrearProducto $accion): JsonResponse
    {
        /** @var array{clave: string, nombre: string, tipo: string, descripcion?: string|null, con_garantia?: bool, requiere_autorizacion_dual?: bool} $datos */
        $datos = $request->validated();
        $producto = $accion->ejecutar($datos);

        return (new ProductoRecurso($producto))->response()->setStatusCode(201);
    }

    public function show(Request $request, ProductoCrediticio $producto): ProductoRecurso
    {
        $this->autorizar($request, Permisos::PRODUCTO_VER);

        return new ProductoRecurso($producto->load('versionVigente'));
    }

    public function update(ProductoSolicitud $request, ProductoCrediticio $producto, ActualizarProducto $accion): ProductoRecurso
    {
        return new ProductoRecurso($accion->ejecutar($producto, $request->validated())->load('versionVigente'));
    }

    public function suspender(Request $request, ProductoCrediticio $producto, CambiarEstadoProducto $accion): ProductoRecurso
    {
        return $this->cambiarEstado($request, $producto, $accion, EstadoProducto::Suspendido, Permisos::PRODUCTO_SUSPENDER);
    }

    public function reactivar(Request $request, ProductoCrediticio $producto, CambiarEstadoProducto $accion): ProductoRecurso
    {
        return $this->cambiarEstado($request, $producto, $accion, EstadoProducto::Activo, Permisos::PRODUCTO_REACTIVAR);
    }

    public function retirar(Request $request, ProductoCrediticio $producto, CambiarEstadoProducto $accion): ProductoRecurso
    {
        return $this->cambiarEstado($request, $producto, $accion, EstadoProducto::Retirado, Permisos::PRODUCTO_RETIRAR);
    }

    public function simular(SimularSolicitud $request, ProductoCrediticio $producto, SimularCredito $accion): JsonResponse
    {
        $datos = $request->aDatos();
        if ($datos->sucursalUuid !== null) {
            $this->idSucursal($datos->sucursalUuid);
        }

        return response()->json(['data' => $accion->ejecutar($producto, $datos)]);
    }

    private function cambiarEstado(Request $request, ProductoCrediticio $producto, CambiarEstadoProducto $accion, EstadoProducto $destino, string $permiso): ProductoRecurso
    {
        $this->autorizar($request, $permiso);
        $datos = $request->validate(['motivo' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return new ProductoRecurso($accion->ejecutar($producto, $destino, $this->usuario($request), $datos['motivo'] ?? null)->load('versionVigente'));
    }
}
