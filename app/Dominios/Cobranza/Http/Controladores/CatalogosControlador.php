<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Http\Controladores;

use App\Dominios\Cobranza\Enums\TipoAlertaCobranza;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Http\Recursos\PresentadorCobranza;
use App\Dominios\Cobranza\Modelos\AlertaCobranza;
use App\Dominios\Cobranza\Modelos\ResultadoGestion;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\CatalogoResultadosGestion;
use App\Dominios\Cobranza\Servicios\ConfiguracionCobranza;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Catálogo de resultados de gestión, alertas de cobranza y configuración del dominio.
 */
final class CatalogosControlador extends ControladorCobranza
{
    public function resultados(Request $request, CatalogoResultadosGestion $catalogo): JsonResponse
    {
        $this->autorizar($request, Permisos::RESULTADO_VER);
        $catalogo->asegurar();

        return response()->json(['data' => ResultadoGestion::query()->orderBy('orden')->orderBy('clave')->get()
            ->map(fn (ResultadoGestion $r) => PresentadorCobranza::resultado($r))->all()]);
    }

    public function guardarResultado(Request $request, CatalogoResultadosGestion $catalogo, ?string $resultado = null): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::RESULTADO_CONFIGURAR, $this->ambitoEmpresa());
        $datos = $request->validate([
            'clave' => [$resultado === null ? 'required' : 'prohibited', 'string', 'max:40', 'regex:/^[a-z][a-z0-9_]*$/'],
            'nombre' => [$resultado === null ? 'required' : 'sometimes', 'string', 'max:120'],
            'es_contacto' => ['sometimes', 'boolean'],
            'requiere_promesa' => ['sometimes', 'boolean'],
            'requiere_siguiente_accion' => ['sometimes', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
            'orden' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ]);
        $existente = null;
        if ($resultado !== null) {
            /** @var ResultadoGestion|null $existente */
            $existente = ResultadoGestion::query()->where('uuid', $resultado)->first();
            if ($existente === null) {
                throw ErrorCobranza::noEncontrado('El resultado de gestión');
            }
        }
        $r = $catalogo->guardar($existente, $datos, $usuario);

        return response()->json(['data' => PresentadorCobranza::resultado($r)], $resultado === null ? 201 : 200);
    }

    public function alertas(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::ALERTA_VER);
        $datos = $request->validate([
            'tipo' => ['nullable', Rule::enum(TipoAlertaCobranza::class)],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $q = AlertaCobranza::query()->orderByDesc('generada_en')->orderByDesc('id')
            ->when(isset($datos['tipo']), fn ($w) => $w->where('tipo', $datos['tipo']))
            ->when(isset($datos['desde']), fn ($w) => $w->where('fecha_negocio', '>=', $datos['desde']))
            ->when(isset($datos['hasta']), fn ($w) => $w->where('fecha_negocio', '<=', $datos['hasta']));
        $this->filtrarPorAlcance($q->getQuery(), $usuario, Permisos::ALERTA_VER, 'sucursal_id');
        $pagina = $q->paginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (AlertaCobranza $a) => PresentadorCobranza::alerta($a))->all(),
            'meta' => ['total' => $pagina->total(), 'pagina' => $pagina->currentPage(), 'por_pagina' => $pagina->perPage()],
        ]);
    }

    public function configuracion(Request $request, ConfiguracionCobranza $config): JsonResponse
    {
        $this->autorizar($request, Permisos::CONFIGURACION_VER);

        return response()->json(['data' => $config->todo()]);
    }

    public function guardarConfiguracion(Request $request, ConfiguracionCobranza $config): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CONFIGURACION_EDITAR, $this->ambitoEmpresa());
        $valores = $request->validate(['valores' => ['required', 'array', 'min:1']])['valores'];
        try {
            $config->guardar($valores, $usuario->id);
        } catch (InvalidArgumentException $e) {
            throw new ErrorCobranza('configuracion_invalida', $e->getMessage(), ['valores' => [$e->getMessage()]]);
        }

        return response()->json(['data' => $config->todo()]);
    }
}
