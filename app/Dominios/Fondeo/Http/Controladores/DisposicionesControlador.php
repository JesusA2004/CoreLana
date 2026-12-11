<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Controladores;

use App\Dominios\Fondeo\Enums\EstadoDisposicion;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Http\Recursos\DisposicionRecurso;
use App\Dominios\Fondeo\Http\Recursos\PagoPasivoRecurso;
use App\Dominios\Fondeo\Modelos\DevengoInteresPasivo;
use App\Dominios\Fondeo\Modelos\DisposicionFondeo;
use App\Dominios\Fondeo\Modelos\PagoPasivo;
use App\Dominios\Fondeo\Permisos;
use App\Dominios\Fondeo\Servicios\ServicioDisposiciones;
use App\Dominios\MotorFinanciero\Datos\Cuota;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Pasivo de fondeo: disposiciones (con calendario del Motor), pagos al fondeador y devengo de intereses.
 * Disposiciones y pagos: Idempotency-Key obligatoria y permiso con monto.
 */
final class DisposicionesControlador extends ControladorFondeo
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::DISPOSICION_VER);
        $filtros = $request->validate([
            'linea_uuid' => ['nullable', 'uuid'],
            'fuente_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoDisposicion::class)],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $lineaId = isset($filtros['linea_uuid']) ? $this->buscarLinea($filtros['linea_uuid'])->id : null;
        $fuenteId = isset($filtros['fuente_uuid']) ? $this->buscarFuente($filtros['fuente_uuid'])->id : null;

        $disposiciones = DisposicionFondeo::query()->with(['linea', 'fuente'])
            ->when($lineaId !== null, fn ($q) => $q->where('linea_fondeo_id', $lineaId))
            ->when($fuenteId !== null, fn ($q) => $q->where('fuente_fondeo_id', $fuenteId))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->orderByDesc('fecha_disposicion')->orderByDesc('id')
            ->cursorPaginate($this->porPagina($request));

        return DisposicionRecurso::collection($disposiciones);
    }

    public function show(Request $request, string $disposicion): DisposicionRecurso
    {
        $this->autorizar($request, Permisos::DISPOSICION_VER);

        return (new DisposicionRecurso($this->buscarDisposicion($disposicion)->load('cuotas')))->conCalendario();
    }

    /** Simula el calendario del pasivo (sin registrar nada). */
    public function simular(Request $request, ServicioDisposiciones $servicio): JsonResponse
    {
        $this->autorizar($request, Permisos::DISPOSICION_VER);
        $datos = $request->validate([
            'monto' => ['required', ...self::REGLA_MONTO],
            'tasa_anual' => ['required', ...self::REGLA_TASA],
            ...self::reglasCalendario(),
        ]);
        $tabla = $servicio->calendario(
            $datos['monto'], $datos['tasa_anual'], MetodoAmortizacion::from($datos['metodo_amortizacion']), Frecuencia::from($datos['frecuencia']),
            (int) $datos['plazo'], $datos['fecha_disposicion'], ConvencionDias::from($datos['convencion_dias'] ?? 'real_360'), $datos['fecha_primer_pago'] ?? null,
        );

        return response()->json(['data' => [
            'total_interes' => (string) array_reduce($tabla->cuotas, fn ($s, Cuota $c) => $s->plus($c->interes), Decimal::monto(0)),
            'calendario' => array_map(fn (Cuota $c) => [
                'numero' => $c->numero,
                'fecha_vencimiento' => $c->fechaVencimiento->format('Y-m-d'),
                'dias' => $c->dias,
                'saldo_inicial' => (string) $c->saldoInicial,
                'capital' => (string) $c->capital,
                'interes' => (string) $c->interes,
                'total' => (string) $c->capital->plus($c->interes),
                'saldo_final' => (string) $c->saldoFinal,
            ], $tabla->cuotas),
        ]]);
    }

    public function store(Request $request, string $linea, ServicioDisposiciones $servicio): JsonResponse
    {
        $datos = $request->validate([
            'monto' => ['required', ...self::REGLA_MONTO, 'not_regex:/^0+(\.0+)?$/'],
            'tasa_anual' => ['sometimes', 'nullable', ...self::REGLA_TASA],
            'comision' => ['sometimes', 'nullable', ...self::REGLA_MONTO],
            'cuenta_bancaria_uuid' => ['sometimes', 'nullable', 'uuid'],
            'cuenta_contable_banco' => ['sometimes', 'nullable', 'string', 'max:40'],
            'referencia' => ['sometimes', 'nullable', 'string', 'max:120'],
            ...self::reglasCalendario(),
        ]);
        $usuario = $this->autorizar($request, Permisos::DISPOSICION_REGISTRAR, null, Decimal::monto($datos['monto']));
        $modelo = $this->buscarLinea($linea);
        $parametros = $this->conCuentaBancaria($datos);

        return $this->idempotente($request, 'fondeo.disposicion.registrar', $datos + ['linea' => $linea], function () use ($servicio, $modelo, $parametros, $usuario, $request) {
            $disposicion = $servicio->disponer($modelo, $parametros, $usuario->id);

            return [(new DisposicionRecurso($disposicion->load(['linea', 'fuente', 'cuotas'])))->conCalendario()->toArray($request), $disposicion];
        });
    }

    public function pagos(Request $request, string $disposicion): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::PAGO_VER);
        $modelo = $this->buscarDisposicion($disposicion);

        $pagos = PagoPasivo::query()->with('disposicion')
            ->where('disposicion_fondeo_id', $modelo->id)
            ->orderBy('fecha_pago')->orderBy('id')
            ->cursorPaginate($this->porPagina($request));

        return PagoPasivoRecurso::collection($pagos);
    }

    public function pagar(Request $request, string $disposicion, ServicioDisposiciones $servicio): JsonResponse
    {
        $datos = $request->validate([
            'fecha_pago' => ['required', 'date_format:Y-m-d'],
            'capital' => ['required', ...self::REGLA_MONTO],
            'interes' => ['required', ...self::REGLA_MONTO],
            'comision' => ['sometimes', 'nullable', ...self::REGLA_MONTO],
            'cuenta_bancaria_uuid' => ['sometimes', 'nullable', 'uuid'],
            'cuenta_contable_banco' => ['sometimes', 'nullable', 'string', 'max:40'],
            'referencia' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);
        $total = Decimal::monto($datos['capital'])->plus(Decimal::monto($datos['interes']))->plus(Decimal::monto($datos['comision'] ?? '0'));
        $usuario = $this->autorizar($request, Permisos::PAGO_REGISTRAR, null, $total);
        $modelo = $this->buscarDisposicion($disposicion);
        $parametros = $this->conCuentaBancaria($datos);

        return $this->idempotente($request, 'fondeo.pago_pasivo.registrar', $datos + ['disposicion' => $disposicion], function () use ($servicio, $modelo, $parametros, $usuario, $request) {
            $pago = $servicio->pagar($modelo, $parametros, $usuario->id);

            return [(new PagoPasivoRecurso($pago->load('disposicion')))->toArray($request), $pago];
        });
    }

    /**
     * Devenga intereses del pasivo hasta `fecha` (todas las disposiciones vigentes o solo una).
     * Idempotente por naturaleza: lo ya devengado no se repite (único por disposición y fecha).
     */
    public function devengar(Request $request, ServicioDisposiciones $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::DEVENGO_EJECUTAR);
        $datos = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'disposicion_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);

        if (isset($datos['disposicion_uuid'])) {
            $devengo = $servicio->devengar($this->buscarDisposicion($datos['disposicion_uuid']), $datos['fecha'], $usuario->id);
            $devengos = $devengo === null ? [] : [$devengo];
        } else {
            $devengos = $servicio->devengarTodas($datos['fecha'], $usuario->id);
        }

        return response()->json(['data' => array_map(fn (DevengoInteresPasivo $d) => [
            'uuid' => $d->uuid,
            'disposicion_uuid' => DisposicionFondeo::query()->whereKey($d->disposicion_fondeo_id)->value('uuid'),
            'fecha_desde' => $d->fecha_desde->toDateString(),
            'fecha_hasta' => $d->fecha_hasta->toDateString(),
            'dias' => $d->dias,
            'saldo_base' => (string) $d->saldo_base,
            'monto' => (string) $d->monto,
        ], $devengos)]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private static function reglasCalendario(): array
    {
        return [
            'fecha_disposicion' => ['required', 'date_format:Y-m-d'],
            'plazo' => ['required', 'integer', 'min:1', 'max:600'],
            'frecuencia' => ['required', Rule::enum(Frecuencia::class)],
            'metodo_amortizacion' => ['required', Rule::enum(MetodoAmortizacion::class)],
            'convencion_dias' => ['sometimes', 'nullable', 'in:real_360,real_365,30_360,real_real'],
            'fecha_primer_pago' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after:fecha_disposicion'],
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function conCuentaBancaria(array $datos): array
    {
        if (! empty($datos['cuenta_bancaria_uuid'])) {
            $id = CuentaBancaria::query()->where('uuid', $datos['cuenta_bancaria_uuid'])->value('id');
            if ($id === null) {
                throw ErrorFondeo::noEncontrado('cuenta_bancaria');
            }
            $datos['cuenta_bancaria_id'] = (int) $id;
        }
        unset($datos['cuenta_bancaria_uuid']);

        return $datos;
    }
}
