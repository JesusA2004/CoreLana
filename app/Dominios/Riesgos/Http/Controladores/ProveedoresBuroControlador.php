<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Http\Controladores;

use App\Dominios\Riesgos\Enums\AmbienteBuro;
use App\Dominios\Riesgos\Enums\ClaveProveedorBuro;
use App\Dominios\Riesgos\Modelos\CatalogoProveedorBuro;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;
use App\Dominios\Riesgos\Permisos;
use App\Dominios\Riesgos\Servicios\ServicioConfiguracionBuro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Catálogo de proveedores y configuración por empresa (credenciales nunca se devuelven).
 */
final class ProveedoresBuroControlador extends ControladorRiesgos
{
    public function proveedores(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::PROVEEDOR_VER);

        return response()->json(['data' => CatalogoProveedorBuro::query()->where('activo', true)->orderBy('id')->get()
            ->map(fn (CatalogoProveedorBuro $p) => Presentador::proveedor($p))->all()]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::PROVEEDOR_VER);

        return response()->json(['data' => ConfiguracionBuroEmpresa::query()->with('proveedor')->orderBy('id')->get()
            ->map(fn (ConfiguracionBuroEmpresa $c) => Presentador::configuracion($c))->all()]);
    }

    public function show(Request $request, string $configuracion): JsonResponse
    {
        $this->autorizar($request, Permisos::PROVEEDOR_VER);

        return response()->json(['data' => Presentador::configuracion($this->buscar($configuracion))]);
    }

    public function store(Request $request, ServicioConfiguracionBuro $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::PROVEEDOR_CONFIGURAR);
        $datos = $request->validate([
            'proveedor' => ['required', Rule::in(ClaveProveedorBuro::valores())],
            'ambiente' => ['required', Rule::in(AmbienteBuro::valores())],
            ...self::reglasComunes(),
        ]);

        $config = $servicio->crear($datos, $usuario->id);

        return response()->json(['data' => Presentador::configuracion($config)], 201);
    }

    public function update(Request $request, string $configuracion, ServicioConfiguracionBuro $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::PROVEEDOR_CONFIGURAR);
        $datos = $request->validate(self::reglasComunes());
        $config = $servicio->actualizar($this->buscar($configuracion), $datos, $usuario->id);

        return response()->json(['data' => Presentador::configuracion($config)]);
    }

    /** @return array<string, mixed> */
    private static function reglasComunes(): array
    {
        return [
            'endpoint_base' => ['sometimes', 'nullable', 'string', 'max:300'],
            'credenciales' => ['sometimes', 'nullable', 'array:'.implode(',', ConfiguracionBuroEmpresa::LLAVES_CREDENCIALES)],
            'credenciales.*' => ['nullable', 'string', 'max:2000'],
            'activo' => ['sometimes', 'boolean'],
            'limite_consultas_dia' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'costo_consulta' => ['sometimes', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'],
            'ventana_reutilizacion_dias' => ['sometimes', 'integer', 'min:0', 'max:365'],
        ];
    }

    private function buscar(string $uuid): ConfiguracionBuroEmpresa
    {
        return $this->porUuid(ConfiguracionBuroEmpresa::class, $uuid, 'configuracion', fn ($q) => $q->with('proveedor'));
    }
}
