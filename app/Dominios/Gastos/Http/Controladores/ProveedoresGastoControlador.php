<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Controladores;

use App\Dominios\Gastos\Http\Recursos\ProveedorGastoRecurso;
use App\Dominios\Gastos\Modelos\ProveedorGasto;
use App\Dominios\Gastos\Permisos;
use App\Dominios\Gastos\Servicios\ServicioCatalogosGasto;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Proveedores de gasto. El RFC se muestra enmascarado; completo con `completo=1` y el permiso
 * gastos.proveedor.ver_rfc (la consulta queda auditada). Búsqueda exacta por RFC vía hash.
 */
final class ProveedoresGastoControlador extends ControladorGastos
{
    public function index(Request $request, HasherPii $hasher): AnonymousResourceCollection
    {
        $usuario = $this->exigirPermiso($request, Permisos::PROVEEDOR_VER);
        $f = $request->validate([
            'nombre' => ['nullable', 'string', 'max:100'],
            'rfc' => ['nullable', 'string', 'max:20'],
            'por_pagina' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $this->resolverCompleto($request, $usuario);

        $pagina = ProveedorGasto::query()
            ->when($f['nombre'] ?? null, fn ($q, $v) => $q->where('nombre', 'ilike', '%'.addcslashes((string) $v, '%_\\').'%'))
            ->when($f['rfc'] ?? null, fn ($q, $v) => $q->where('rfc_hash', $hasher->hash('rfc_proveedor', HasherPii::normalizar((string) $v), $this->contexto->idRequerido())))
            ->orderBy('nombre')
            ->cursorPaginate((int) ($f['por_pagina'] ?? 25));

        return ProveedorGastoRecurso::collection($pagina);
    }

    public function show(Request $request, string $proveedor): ProveedorGastoRecurso
    {
        $usuario = $this->exigirPermiso($request, Permisos::PROVEEDOR_VER);
        $modelo = ProveedorGasto::query()->where('uuid', $proveedor)->firstOrFail();
        $this->resolverCompleto($request, $usuario, $modelo);

        return new ProveedorGastoRecurso($modelo);
    }

    public function store(Request $request, ServicioCatalogosGasto $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::PROVEEDOR_CREAR);
        $d = $request->validate(['nombre' => ['required', 'string', 'max:250'], 'rfc' => ['nullable', 'string', 'max:20']]);

        $datos = ['nombre' => (string) $d['nombre'], 'rfc' => isset($d['rfc']) ? (string) $d['rfc'] : null];

        return (new ProveedorGastoRecurso($servicio->crearProveedor($datos, $usuario)))->response()->setStatusCode(201);
    }

    public function update(Request $request, string $proveedor, ServicioCatalogosGasto $servicio): ProveedorGastoRecurso
    {
        $this->exigirPermiso($request, Permisos::PROVEEDOR_EDITAR);
        $d = $request->validate(['nombre' => ['sometimes', 'string', 'max:250'], 'rfc' => ['sometimes', 'nullable', 'string', 'max:20']]);
        $modelo = ProveedorGasto::query()->where('uuid', $proveedor)->firstOrFail();

        return new ProveedorGastoRecurso($servicio->actualizarProveedor($modelo, $d));
    }

    public function desactivar(Request $request, string $proveedor, ServicioCatalogosGasto $servicio): ProveedorGastoRecurso
    {
        $this->exigirPermiso($request, Permisos::PROVEEDOR_DESACTIVAR);
        $modelo = ProveedorGasto::query()->where('uuid', $proveedor)->firstOrFail();

        return new ProveedorGastoRecurso($servicio->actualizarProveedor($modelo, ['activo' => false]));
    }

    private function resolverCompleto(Request $request, User $usuario, ?ProveedorGasto $modelo = null): void
    {
        $completo = $request->boolean('completo') && $this->autorizador->puede($usuario, Permisos::PROVEEDOR_VER_RFC);
        $request->attributes->set('gastos.ver_rfc', $completo);
        if ($completo) {
            DB::transaction(fn () => app(Auditoria::class)->registrar('gastos.proveedor.rfc_consultado', $modelo, null, null, ['ruta' => $request->path()]));
        }
    }
}
