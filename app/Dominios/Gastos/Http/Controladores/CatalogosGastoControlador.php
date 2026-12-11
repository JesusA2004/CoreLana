<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Controladores;

use App\Dominios\Gastos\Acciones\InstalarCatalogoGastosBase;
use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\TipoKpiGasto;
use App\Dominios\Gastos\Http\Recursos\CategoriaGastoRecurso;
use App\Dominios\Gastos\Http\Recursos\ClasificacionGastoRecurso;
use App\Dominios\Gastos\Modelos\CategoriaGasto;
use App\Dominios\Gastos\Modelos\ClasificacionGasto;
use App\Dominios\Gastos\Permisos;
use App\Dominios\Gastos\Servicios\ServicioCatalogosGasto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Catálogos de gastos: clasificaciones KPI/OPEX, categorías jerárquicas e instalación del catálogo base.
 * La configuración es corporativa: crear/editar exige asignación a nivel empresa.
 */
final class CatalogosGastoControlador extends ControladorGastos
{
    private const RELACIONES = ['padre', 'clasificacion', 'cuentaContable'];

    public function clasificaciones(Request $request): AnonymousResourceCollection
    {
        $this->exigirPermiso($request, Permisos::CLASIFICACION_VER);

        return ClasificacionGastoRecurso::collection(ClasificacionGasto::query()->orderBy('orden')->orderBy('clave')->get());
    }

    public function crearClasificacion(Request $request, ServicioCatalogosGasto $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::CLASIFICACION_GESTIONAR, true);
        $d = $request->validate([
            'clave' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,39}$/'],
            'nombre' => ['required', 'string', 'max:150'],
            'tipo_kpi' => ['required', Rule::enum(TipoKpiGasto::class)],
            'cuenta_para_opex' => ['nullable', 'boolean'],
            'cuenta_para_ebitda' => ['nullable', 'boolean'],
            'orden' => ['nullable', 'integer', 'between:0,32000'],
        ]);

        $datos = [
            'clave' => (string) $d['clave'], 'nombre' => (string) $d['nombre'], 'tipo_kpi' => (string) $d['tipo_kpi'],
            'cuenta_para_opex' => isset($d['cuenta_para_opex']) ? (bool) $d['cuenta_para_opex'] : null,
            'cuenta_para_ebitda' => isset($d['cuenta_para_ebitda']) ? (bool) $d['cuenta_para_ebitda'] : null,
            'orden' => isset($d['orden']) ? (int) $d['orden'] : null,
        ];

        return (new ClasificacionGastoRecurso($servicio->crearClasificacion($datos, $usuario)))->response()->setStatusCode(201);
    }

    public function actualizarClasificacion(Request $request, string $clasificacion, ServicioCatalogosGasto $servicio): ClasificacionGastoRecurso
    {
        $this->exigirPermiso($request, Permisos::CLASIFICACION_GESTIONAR, true);
        $d = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:150'],
            'tipo_kpi' => ['sometimes', Rule::enum(TipoKpiGasto::class)],
            'cuenta_para_opex' => ['sometimes', 'boolean'],
            'cuenta_para_ebitda' => ['sometimes', 'boolean'],
            'activa' => ['sometimes', 'boolean'],
            'orden' => ['sometimes', 'integer', 'between:0,32000'],
        ]);
        $modelo = ClasificacionGasto::query()->where('uuid', $clasificacion)->firstOrFail();

        return new ClasificacionGastoRecurso($servicio->actualizarClasificacion($modelo, $d));
    }

    public function categorias(Request $request): AnonymousResourceCollection
    {
        $this->exigirPermiso($request, Permisos::CATEGORIA_VER);
        $activas = $request->boolean('solo_activas');

        return CategoriaGastoRecurso::collection(CategoriaGasto::query()->with(self::RELACIONES)
            ->when($activas, fn ($q) => $q->where('activa', true))
            ->orderBy('orden')->orderBy('clave')->get());
    }

    public function crearCategoria(Request $request, ServicioCatalogosGasto $servicio): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::CATEGORIA_CREAR, true);
        $d = $request->validate(['clave' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,39}$/']] + $this->reglasCategoria('required'));

        return (new CategoriaGastoRecurso($servicio->crearCategoria($d)->load(self::RELACIONES)))->response()->setStatusCode(201);
    }

    public function actualizarCategoria(Request $request, string $categoria, ServicioCatalogosGasto $servicio): CategoriaGastoRecurso
    {
        $this->exigirPermiso($request, Permisos::CATEGORIA_EDITAR, true);
        $d = $request->validate($this->reglasCategoria('sometimes') + ['activa' => ['sometimes', 'boolean']]);
        $modelo = CategoriaGasto::query()->where('uuid', $categoria)->firstOrFail();

        return new CategoriaGastoRecurso($servicio->actualizarCategoria($modelo, $d)->load(self::RELACIONES));
    }

    public function desactivarCategoria(Request $request, string $categoria, ServicioCatalogosGasto $servicio): CategoriaGastoRecurso
    {
        $this->exigirPermiso($request, Permisos::CATEGORIA_DESACTIVAR, true);
        $modelo = CategoriaGasto::query()->where('uuid', $categoria)->firstOrFail();

        return new CategoriaGastoRecurso($servicio->desactivarCategoria($modelo)->load(self::RELACIONES));
    }

    public function instalarBase(Request $request, InstalarCatalogoGastosBase $accion): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::CATALOGO_INSTALAR, true);

        return response()->json(['data' => $accion->ejecutar()]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function reglasCategoria(string $req): array
    {
        return [
            'nombre' => [$req, 'string', 'max:150'],
            'padre' => ['nullable', 'uuid'],
            'clasificacion' => ['nullable', 'uuid'],
            'cuenta_contable' => ['nullable', 'string', 'max:40'],
            'requiere_comprobante' => ['sometimes', 'boolean'],
            'requiere_autorizacion_desde' => ['nullable', ...self::REGLA_MONTO],
            'autorizacion_dual_desde' => ['nullable', ...self::REGLA_MONTO],
            'iva_aplicable' => ['sometimes', 'boolean'],
            'tasa_iva' => ['nullable', 'string', 'regex:/^0(\.\d{1,12})?$/'],
            'nombre_lendus' => ['nullable', 'string', 'max:150'],
            'alcance_por_omision' => ['nullable', Rule::enum(AlcanceAtribucionGasto::class)],
            'orden' => ['sometimes', 'integer', 'between:0,32000'],
        ];
    }
}
