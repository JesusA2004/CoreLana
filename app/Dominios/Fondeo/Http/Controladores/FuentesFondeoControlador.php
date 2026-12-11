<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Controladores;

use App\Dominios\Fondeo\Acciones\InstalarReglasFondeo;
use App\Dominios\Fondeo\Datos\ContextoElegibilidad;
use App\Dominios\Fondeo\Datos\ResultadoElegibilidad;
use App\Dominios\Fondeo\Enums\EstadoFuenteFondeo;
use App\Dominios\Fondeo\Enums\GarantiaFondeo;
use App\Dominios\Fondeo\Enums\TipoFuenteFondeo;
use App\Dominios\Fondeo\Enums\TipoTasaFondeo;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Http\Recursos\FuenteFondeoRecurso;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Permisos;
use App\Dominios\Fondeo\Servicios\AsignadorFuenteFondeo;
use App\Dominios\Fondeo\Servicios\ServicioFuentesFondeo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Fuentes de fondeo: catálogo, condiciones, criterios de elegibilidad, evaluación y exposición.
 */
final class FuentesFondeoControlador extends ControladorFondeo
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::FUENTE_VER);
        $filtros = $request->validate([
            'estado' => ['nullable', Rule::enum(EstadoFuenteFondeo::class)],
            'tipo' => ['nullable', Rule::enum(TipoFuenteFondeo::class)],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $fuentes = FuenteFondeo::query()
            ->with(['productosElegibles', 'sucursalesElegibles'])
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->orderBy('id')
            ->cursorPaginate($this->porPagina($request));

        return FuenteFondeoRecurso::collection($fuentes);
    }

    public function show(Request $request, string $fuente): FuenteFondeoRecurso
    {
        $this->autorizar($request, Permisos::FUENTE_VER);

        return new FuenteFondeoRecurso($this->buscarFuente($fuente));
    }

    public function store(Request $request, ServicioFuentesFondeo $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::FUENTE_CREAR);
        $datos = $request->validate($this->reglas(true));
        [$atributos, $productos, $sucursales] = $this->traducir($datos);

        return $this->idempotente($request, 'fondeo.fuente.crear', $datos, function () use ($servicio, $atributos, $productos, $sucursales, $usuario, $request) {
            $fuente = $servicio->crear($atributos, $productos, $sucursales, $usuario->id);

            return [(new FuenteFondeoRecurso($fuente->load(['productosElegibles', 'sucursalesElegibles'])))->toArray($request), $fuente];
        });
    }

    public function update(Request $request, string $fuente, ServicioFuentesFondeo $servicio): FuenteFondeoRecurso
    {
        $this->autorizar($request, Permisos::FUENTE_EDITAR);
        $modelo = $this->buscarFuente($fuente);
        $datos = $request->validate($this->reglas(false));
        [$atributos, $productos, $sucursales] = $this->traducir($datos);

        $actualizada = $servicio->actualizar($modelo, $atributos, $productos, $sucursales);

        return new FuenteFondeoRecurso($actualizada->load(['productosElegibles', 'sucursalesElegibles']));
    }

    public function estado(Request $request, string $fuente, ServicioFuentesFondeo $servicio): FuenteFondeoRecurso
    {
        $usuario = $this->autorizar($request, Permisos::FUENTE_CAMBIAR_ESTADO);
        $modelo = $this->buscarFuente($fuente);
        $datos = $request->validate([
            'estado' => ['required', Rule::enum(EstadoFuenteFondeo::class)],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $actualizada = $servicio->cambiarEstado($modelo, EstadoFuenteFondeo::from($datos['estado']), $datos['motivo'], $usuario->id);

        return new FuenteFondeoRecurso($actualizada->load(['productosElegibles', 'sucursalesElegibles']));
    }

    /**
     * Evalúa qué fuentes admiten un crédito con producto, sucursal, monto y plazo dados.
     */
    public function elegibilidad(Request $request, AsignadorFuenteFondeo $asignador): JsonResponse
    {
        $datos = $request->validate([
            'producto_uuid' => ['nullable', 'uuid'],
            'sucursal_uuid' => ['nullable', 'uuid'],
            'monto' => ['required', ...self::REGLA_MONTO],
            'plazo_dias' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'moneda' => ['nullable', 'regex:/^[A-Z]{3}$/'],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'solo_elegibles' => ['nullable', 'boolean'],
        ]);
        $sucursalId = isset($datos['sucursal_uuid']) ? $this->idDe(Sucursal::class, $datos['sucursal_uuid'], 'sucursal') : null;
        $this->autorizar($request, Permisos::FUENTE_ELEGIBILIDAD, new AmbitoOperacion($this->contexto->idRequerido(), sucursalId: $sucursalId));
        $productoId = isset($datos['producto_uuid']) ? $this->idDe(ProductoCrediticio::class, $datos['producto_uuid'], 'producto') : null;

        $contexto = new ContextoElegibilidad($productoId, $sucursalId, $datos['monto'], $datos['plazo_dias'] ?? null, $datos['moneda'] ?? 'MXN', $datos['fecha'] ?? null);
        $resultados = ($datos['solo_elegibles'] ?? false) ? $asignador->fuentesElegibles($contexto) : $asignador->evaluar($contexto);

        return response()->json(['data' => array_map(fn (ResultadoElegibilidad $r) => $r->aArreglo(), $resultados)]);
    }

    public function exposicion(Request $request, AsignadorFuenteFondeo $asignador): JsonResponse
    {
        $this->autorizar($request, Permisos::EXPOSICION_VER);
        $total = $asignador->carteraAsignadaTotal();

        return response()->json([
            'data' => array_map(fn ($c) => $c->aArreglo(), $asignador->concentracion()),
            'meta' => ['cartera_asignada_total' => (string) $total],
        ]);
    }

    public function exposicionFuente(Request $request, string $fuente, AsignadorFuenteFondeo $asignador): JsonResponse
    {
        $this->autorizar($request, Permisos::EXPOSICION_VER);

        return response()->json(['data' => $asignador->concentracionDe($this->buscarFuente($fuente))->aArreglo()]);
    }

    public function instalarReglas(Request $request, InstalarReglasFondeo $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::REGLAS_INSTALAR);

        return response()->json(['data' => ['instalados' => $accion->ejecutar(), 'eventos' => array_keys(InstalarReglasFondeo::REGLAS)]]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function reglas(bool $alta): array
    {
        $req = $alta ? 'required' : 'sometimes';
        $tasa = ['sometimes', 'nullable', ...self::REGLA_TASA];
        $monto = ['sometimes', 'nullable', ...self::REGLA_MONTO];

        return [
            'clave' => [$alta ? 'required' : 'prohibited', 'string', 'max:40', 'regex:/^[A-Za-z0-9\-_.]+$/'],
            'nombre' => [$req, 'string', 'max:200'],
            'tipo' => [$req, Rule::enum(TipoFuenteFondeo::class)],
            'moneda' => [$alta ? 'sometimes' : 'prohibited', 'regex:/^[A-Z]{3}$/'],
            'persona_uuid' => ['sometimes', 'nullable', 'uuid'],
            'tipo_tasa' => ['sometimes', Rule::enum(TipoTasaFondeo::class)],
            'tasa_pasiva_anual' => $tasa,
            'tasa_referencia' => ['sometimes', 'nullable', 'string', 'max:30'],
            'convencion_dias' => ['sometimes', 'in:real_360,real_365,30_360'],
            'comision_apertura' => ['sometimes', ...self::REGLA_TASA],
            'comision_disposicion' => ['sometimes', ...self::REGLA_TASA],
            'comision_no_disposicion' => ['sometimes', ...self::REGLA_TASA],
            'garantia_requerida' => ['sometimes', Rule::enum(GarantiaFondeo::class)],
            'porcentaje_garantia_liquida' => $tasa,
            'aforo' => $tasa,
            'porcentaje_cartera_elegible' => $tasa,
            'limite_exposicion' => $monto,
            'monto_minimo_credito' => $monto,
            'monto_maximo_credito' => $monto,
            'plazo_maximo_dias' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:36500'],
            'prioridad' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'observaciones' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'productos' => ['sometimes', 'array', 'max:200'],
            'productos.*' => ['uuid'],
            'sucursales' => ['sometimes', 'array', 'max:500'],
            'sucursales.*' => ['uuid'],
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{0: array<string, mixed>, 1: list<int>|null, 2: list<int>|null}
     */
    private function traducir(array $datos): array
    {
        $atributos = $datos;
        unset($atributos['productos'], $atributos['sucursales'], $atributos['persona_uuid']);
        if (array_key_exists('persona_uuid', $datos)) {
            $atributos['persona_id'] = $datos['persona_uuid'] === null ? null : $this->idDe(Persona::class, $datos['persona_uuid'], 'persona');
        }
        if (isset($atributos['tipo_tasa']) && $atributos['tipo_tasa'] === 'fija' && ! array_key_exists('tasa_referencia', $atributos)) {
            $atributos['tasa_referencia'] = null;
        }
        if (isset($atributos['monto_minimo_credito'], $atributos['monto_maximo_credito'])
            && BigDecimal::of((string) $atributos['monto_maximo_credito'])->isLessThan((string) $atributos['monto_minimo_credito'])) {
            throw new ErrorFondeo('rango_monto_invalido', 'El monto máximo del crédito es menor que el mínimo.');
        }
        if (($atributos['tipo_tasa'] ?? null) === 'variable' && empty($atributos['tasa_referencia'])) {
            throw new ErrorFondeo('tasa_referencia_requerida', 'Una tasa variable requiere tasa de referencia.');
        }

        $productos = isset($datos['productos']) ? $this->idsDe(ProductoCrediticio::class, $datos['productos'], 'producto') : null;
        $sucursales = isset($datos['sucursales']) ? $this->idsDe(Sucursal::class, $datos['sucursales'], 'sucursal') : null;

        return [$atributos, $productos, $sucursales];
    }

    /**
     * @param  class-string<Model>  $modelo
     */
    private function idDe(string $modelo, string $uuid, string $nombre): int
    {
        $id = $modelo::query()->where('uuid', $uuid)->value('id');
        if ($id === null) {
            throw ErrorFondeo::noEncontrado($nombre);
        }

        return (int) $id;
    }

    /**
     * @param  class-string<Model>  $modelo
     * @param  list<string>  $uuids
     * @return list<int>
     */
    private function idsDe(string $modelo, array $uuids, string $nombre): array
    {
        $uuids = array_values(array_unique($uuids));
        $ids = $modelo::query()->whereIn('uuid', $uuids)->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (count($ids) !== count($uuids)) {
            throw ErrorFondeo::noEncontrado($nombre);
        }

        return array_values($ids);
    }
}
