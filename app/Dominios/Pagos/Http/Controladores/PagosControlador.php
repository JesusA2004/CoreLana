<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Http\Controladores;

use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Pagos\Datos\DatosPagoBancario;
use App\Dominios\Pagos\Datos\DatosPagoCaja;
use App\Dominios\Pagos\Datos\DatosPagoCampo;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Http\Recursos\PresentadorPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ConstructorComprobante;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Nucleo\Dinero\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * API de pagos: consulta, registro en caja / campo / banco, simulación, comprobante y resolución
 * de pagos en revisión. Toda operación de dinero exige Idempotency-Key.
 */
final class PagosControlador extends ControladorPagos
{
    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::PAGO_VER);
        $f = $request->validate([
            'credito_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::in(array_map(fn (EstadoPago $e) => $e->value, EstadoPago::cases()))],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $q = Pago::query()->orderByDesc('id');
        if (isset($f['credito_uuid'])) {
            $q->where('credito_id', $this->buscarCredito($f['credito_uuid'])->id);
        }
        if (isset($f['estado'])) {
            $q->where('estado', $f['estado']);
        }
        if (isset($f['desde'])) {
            $q->where('fecha_valor', '>=', $f['desde']);
        }
        if (isset($f['hasta'])) {
            $q->where('fecha_valor', '<=', $f['hasta']);
        }
        $pagina = $q->cursorPaginate((int) ($f['por_pagina'] ?? 50));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (Pago $p) => PresentadorPago::pago($p))->all(),
            'siguiente' => $pagina->nextCursor()?->encode(),
        ]);
    }

    public function show(Request $request, string $pago): JsonResponse
    {
        $modelo = $this->buscarPago($pago);
        $this->autorizar($request, Permisos::PAGO_VER, $modelo->ambito());

        return response()->json(['data' => PresentadorPago::pago($modelo, true)]);
    }

    /** POST /pagos/caja — ventanilla (sesión de caja del cajero o su continuidad). */
    public function registrarCaja(Request $request, ServicioPagos $pagos): JsonResponse
    {
        $d = $request->validate([
            'credito_uuid' => ['required', 'uuid'],
            'monto' => self::reglaMonto(),
            'medio' => ['nullable', 'string', 'max:40'],
            'fecha_valor' => ['nullable', 'date_format:Y-m-d'],
            'caja_uuid' => ['nullable', 'uuid'],
            'referencia_externa' => ['nullable', 'string', 'max:100'],
            'operacion' => ['nullable', 'string', 'max:40'],
            'estrategia_excedente' => ['nullable', Rule::enum(EstrategiaExcedente::class)],
        ]);
        $credito = $this->buscarCredito($d['credito_uuid']);
        $usuario = $this->autorizar($request, Permisos::PAGO_REGISTRAR_CAJA, $credito->ambito(), Decimal::monto($d['monto']));

        return $this->idempotente($request, 'pagos.registrar_caja', $d, function () use ($pagos, $d, $usuario) {
            $r = $pagos->registrarPagoCaja(new DatosPagoCaja(
                creditoUuid: $d['credito_uuid'],
                monto: $d['monto'],
                operador: $usuario,
                medioCodigo: $d['medio'] ?? 'efectivo',
                fechaValor: $d['fecha_valor'] ?? null,
                cajaUuid: $d['caja_uuid'] ?? null,
                referenciaExterna: $d['referencia_externa'] ?? null,
                operacion: $d['operacion'] ?? 'pago_contrato',
                estrategiaExcedente: isset($d['estrategia_excedente']) ? EstrategiaExcedente::from($d['estrategia_excedente']) : EstrategiaExcedente::PagoAdelantado,
            ));

            return [PresentadorPago::resultado($r), $r->pago];
        });
    }

    /** POST /pagos/campo — cobro del gestor (en línea); el mismo origen_offline_uuid es idempotente. */
    public function registrarCampo(Request $request, ServicioPagos $pagos): JsonResponse
    {
        $d = $request->validate([
            'origen_offline_uuid' => ['required', 'uuid'],
            'credito_uuid' => ['nullable', 'uuid', 'required_without:numero_contrato'],
            'numero_contrato' => ['nullable', 'string', 'max:40'],
            'monto' => self::reglaMonto(),
            'fecha_valor' => ['required', 'date_format:Y-m-d'],
            'capturado_en' => ['nullable', 'date'],
            'caja_uuid' => ['nullable', 'uuid'],
            'medio' => ['nullable', 'string', 'max:40'],
            'referencia_externa' => ['nullable', 'string', 'max:100'],
            'folio_ticket' => ['nullable', 'string', 'max:40'],
        ]);
        $usuario = $this->autorizar($request, Permisos::PAGO_REGISTRAR_CAMPO, null, Decimal::monto($d['monto']));
        $dispositivo = $this->dispositivo($usuario);

        return $this->idempotente($request, 'pagos.registrar_campo', $d, function () use ($pagos, $d, $usuario, $dispositivo) {
            $r = $pagos->registrarPagoCampo(new DatosPagoCampo(
                monto: $d['monto'],
                fechaValor: $d['fecha_valor'],
                operador: $usuario,
                origenOfflineUuid: $d['origen_offline_uuid'],
                creditoUuid: $d['credito_uuid'] ?? null,
                numeroContrato: $d['numero_contrato'] ?? null,
                capturadoEn: isset($d['capturado_en']) ? CarbonImmutable::parse($d['capturado_en']) : null,
                dispositivoId: $dispositivo,
                cajaUuid: $d['caja_uuid'] ?? null,
                medioCodigo: $d['medio'] ?? 'efectivo',
                referenciaExterna: $d['referencia_externa'] ?? null,
                folioTicket: $d['folio_ticket'] ?? null,
            ));

            return [PresentadorPago::resultado($r), $r->pago];
        });
    }

    /** POST /pagos/bancarios — registra un abono bancario como pago (por referencia o crédito explícito). */
    public function registrarBancario(Request $request, ServicioPagos $pagos): JsonResponse
    {
        $d = $request->validate([
            'movimiento_bancario_uuid' => ['required', 'uuid'],
            'credito_uuid' => ['nullable', 'uuid'],
            'medio' => ['nullable', 'string', 'max:40'],
            'canal' => ['nullable', Rule::in(['banco', 'conciliacion', 'app', 'nomina'])],
        ]);
        $usuario = $this->autorizar($request, Permisos::PAGO_REGISTRAR_BANCARIO);

        return $this->idempotente($request, 'pagos.registrar_bancario', $d, function () use ($pagos, $d, $usuario) {
            $r = $pagos->registrarPagoBancario(new DatosPagoBancario(
                movimientoBancarioUuid: $d['movimiento_bancario_uuid'],
                operador: $usuario,
                creditoUuid: $d['credito_uuid'] ?? null,
                medioCodigo: $d['medio'] ?? 'deposito_referenciado',
                canal: $d['canal'] ?? 'banco',
            ));

            return [PresentadorPago::resultado($r), $r->pago];
        });
    }

    /** POST /pagos/simular — prelación exacta del motor sin persistir nada (ADR 0007). */
    public function simular(Request $request, ServicioPagos $pagos): JsonResponse
    {
        $d = $request->validate([
            'credito_uuid' => ['required', 'uuid'],
            'monto' => self::reglaMonto(),
            'fecha_valor' => ['nullable', 'date_format:Y-m-d'],
            'estrategia_excedente' => ['nullable', Rule::enum(EstrategiaExcedente::class)],
        ]);
        $credito = $this->buscarCredito($d['credito_uuid']);
        $usuario = $this->autorizar($request, Permisos::PAGO_SIMULAR, $credito->ambito());
        $resultado = $pagos->simular($credito->uuid, $d['monto'], $d['fecha_valor'] ?? null, $usuario,
            isset($d['estrategia_excedente']) ? EstrategiaExcedente::from($d['estrategia_excedente']) : EstrategiaExcedente::PagoAdelantado);

        return response()->json(['data' => $resultado]);
    }

    /** GET /pagos/{uuid}/comprobante — DatosComprobantePago para el ticket. */
    public function comprobante(Request $request, string $pago, ConstructorComprobante $constructor): JsonResponse
    {
        $modelo = $this->buscarPago($pago);
        $usuario = $this->autorizar($request, Permisos::COMPROBANTE_VER, $modelo->ambito());
        if ($modelo->operado_por !== $usuario->id) {
            $this->autorizador->verificar($usuario, Permisos::PAGO_VER, $modelo->ambito());
        }

        return response()->json(['data' => $constructor->comprobante($modelo)->aArreglo()]);
    }

    /** POST /pagos/{uuid}/aplicar — un supervisor resuelve un pago en revisión (opcionalmente asigna crédito). */
    public function aplicarRevision(Request $request, string $pago, ServicioPagos $pagos): JsonResponse
    {
        $d = $request->validate(['credito_uuid' => ['nullable', 'uuid']]);
        $modelo = $this->buscarPago($pago);
        $usuario = $this->autorizar($request, Permisos::PAGO_APLICAR_REVISION, $modelo->ambito(), $modelo->monto);

        return $this->idempotente($request, 'pagos.aplicar_revision', $d + ['pago' => $pago], function () use ($pagos, $pago, $d, $usuario) {
            $r = $pagos->aplicarEnRevision($pago, $usuario, $d['credito_uuid'] ?? null);

            return [PresentadorPago::resultado($r), $r->pago];
        }, 200);
    }
}
