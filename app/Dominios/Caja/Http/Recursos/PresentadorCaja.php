<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Recursos;

use App\Dominios\Caja\Datos\SaldosSesion;
use App\Dominios\Caja\Modelos\ArqueoCaja;
use App\Dominios\Caja\Modelos\AsignacionCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\ComprobanteCaja;
use App\Dominios\Caja\Modelos\CorteCaja;
use App\Dominios\Caja\Modelos\Denominacion;
use App\Dominios\Caja\Modelos\DiferenciaCaja;
use App\Dominios\Caja\Modelos\EntregaDenominacion;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Modelos\TransferenciaCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Representación pública (API v1) de las entidades de Caja: identificadores uuid (nunca id
 * interno), montos como cadena decimal, fechas ISO-8601.
 */
final class PresentadorCaja
{
    /** @var array<int, string|null> */
    private static array $uuidsUsuario = [];

    /** @var array<int, string|null> */
    private static array $nombresUsuario = [];

    /**
     * @return array<string, mixed>
     */
    public static function caja(Caja $caja): array
    {
        $porAplicar = app(ServicioCaja::class)->efectivoPorAplicar($caja);

        return [
            'uuid' => $caja->uuid,
            'codigo' => $caja->codigo,
            'nombre' => $caja->nombre,
            'tipo' => $caja->tipo->value,
            'estado' => $caja->estado->value,
            'sucursal_uuid' => DB::table('sucursales')->where('id', $caja->sucursal_id)->value('uuid'),
            'nodo_uuid' => $caja->nodo_operativo_id !== null ? DB::table('nodos_operativos')->where('id', $caja->nodo_operativo_id)->value('uuid') : null,
            'responsable_uuid' => self::usuario($caja->responsable_usuario_id),
            'moneda' => $caja->moneda,
            'limite_efectivo' => self::monto($caja->limite_efectivo),
            'fondo_fijo' => (string) $caja->fondo_fijo,
            'tolerancia_diferencia' => (string) $caja->tolerancia_diferencia,
            'permite_pagos' => $caja->permite_pagos,
            'permite_desembolsos' => $caja->permite_desembolsos,
            'una_sesion_por_usuario' => $caja->una_sesion_por_usuario,
            'requiere_dispositivo_autorizado' => $caja->requiere_dispositivo_autorizado,
            'cuenta_contable_efectivo' => $caja->cuenta_contable_efectivo,
            'modalidad' => $caja->modalidad->value,
            'conserva_fondo_fijo' => $caja->conserva_fondo_fijo,
            'requiere_ciclo_diario' => $caja->requiere_ciclo_diario,
            'ultimo_evento_ciclo' => $caja->ultimo_evento_ciclo,
            'ultimo_numero_ciclo' => $caja->ultimo_numero_ciclo,
            'sesion_vigente_uuid' => $caja->sesion_vigente_id !== null ? SesionCaja::query()->whereKey($caja->sesion_vigente_id)->value('uuid') : null,
            'encargado_uuid' => self::usuario(AsignacionCaja::query()->where('caja_id', $caja->id)->where('rol', 'encargado')->whereNull('vigente_hasta')->value('usuario_id')),
            'dispositivos_autorizados' => DB::table('dispositivos_caja')->join('dispositivos', 'dispositivos.id', '=', 'dispositivos_caja.dispositivo_id')
                ->where('dispositivos_caja.caja_id', $caja->id)->pluck('dispositivos.uuid')->all(),
            // ADR 0006: efectivo cobrado en sesiones de continuidad aún sin entregar/cerrar.
            'efectivo_por_aplicar' => (string) $porAplicar['monto'],
            'sesiones_continuidad_uuids' => $porAplicar['sesiones'],
            'tiene_efectivo_por_aplicar' => $porAplicar['sesiones'] !== [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function sesion(SesionCaja $sesion, ?SaldosSesion $saldos = null): array
    {
        $datos = [
            'uuid' => $sesion->uuid,
            'folio' => $sesion->folio,
            'caja_uuid' => $sesion->caja->uuid,
            'caja_codigo' => $sesion->caja->codigo,
            'usuario_uuid' => self::usuario($sesion->usuario_id),
            'estado' => $sesion->estado->value,
            'fecha_operativa' => $sesion->fecha_operativa->toDateString(),
            'moneda' => $sesion->moneda,
            'fondo_esperado' => (string) $sesion->fondo_esperado,
            'fondo_contado' => (string) $sesion->fondo_contado,
            'abierta_en' => $sesion->abierta_en->toIso8601String(),
            'en_corte_desde' => $sesion->en_corte_desde?->toIso8601String(),
            'cerrada_en' => $sesion->cerrada_en?->toIso8601String(),
            'cancelada_en' => $sesion->cancelada_en?->toIso8601String(),
            'efectivo_esperado_cierre' => self::monto($sesion->efectivo_esperado_cierre),
            'efectivo_contado_cierre' => self::monto($sesion->efectivo_contado_cierre),
            'diferencia_cierre' => self::monto($sesion->diferencia_cierre),
            'numero_ciclo' => $sesion->numero_ciclo,
            'es_continuidad' => $sesion->es_continuidad,
            'sesion_origen_uuid' => $sesion->sesion_origen_id !== null ? SesionCaja::query()->whereKey($sesion->sesion_origen_id)->value('uuid') : null,
            'efectivo_retenido' => self::monto($sesion->efectivo_retenido),
            'efectivo_entregado' => self::monto($sesion->efectivo_entregado),
            'efectivo_final_cierre' => self::monto($sesion->efectivo_final_cierre),
            'pendiente_entrega_desde' => $sesion->pendiente_entrega_desde?->toIso8601String(),
        ];
        if ($saldos !== null) {
            $datos['saldos'] = $saldos->aArreglo();
        }

        return $datos;
    }

    /**
     * @return array<string, mixed>
     */
    public static function movimiento(MovimientoCaja $m): array
    {
        return [
            'uuid' => $m->uuid,
            'tipo' => $m->tipo->value,
            'naturaleza' => $m->naturaleza->value,
            'medio' => $m->medio->value,
            'monto' => (string) $m->monto,
            'moneda' => $m->moneda,
            'origen_tipo' => $m->origen_tipo,
            'origen_uuid' => $m->origen_uuid,
            'fecha_valor' => $m->fecha_valor->toDateString(),
            'registrado_en' => $m->registrado_en->toIso8601String(),
            'usuario_uuid' => self::usuario($m->usuario_id),
            'autorizado_por_uuid' => self::usuario($m->autorizado_por),
            'revierte_uuid' => $m->movimiento_revertido_id !== null ? MovimientoCaja::query()->whereKey($m->movimiento_revertido_id)->value('uuid') : null,
            'concepto' => $m->concepto,
            'alerta_limite_efectivo' => (bool) ($m->metadatos['alerta_limite_efectivo'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function entrega(EntregaEfectivo $e): array
    {
        $desglose = fn (string $momento) => EntregaDenominacion::query()->with('denominacion')->where('entrega_id', $e->id)->where('momento', $momento)->orderBy('id')->get()
            ->map(fn (EntregaDenominacion $d) => ['tipo' => $d->denominacion->tipo->value, 'valor' => (string) $d->denominacion->valor, 'cantidad' => $d->cantidad, 'importe' => (string) $d->importe])->all();

        return [
            'uuid' => $e->uuid,
            'folio' => $e->folio,
            'estado' => $e->estado->value,
            'caja_uuid' => Caja::query()->whereKey($e->caja_id)->value('uuid'),
            'sesion_uuid' => SesionCaja::query()->whereKey($e->sesion_id)->value('uuid'),
            'caja_codigo' => Caja::query()->whereKey($e->caja_id)->value('codigo'),
            'entregado_por_uuid' => self::usuario($e->entregado_por),
            'entregado_por_nombre' => self::nombreUsuario($e->entregado_por),
            'recibido_por_uuid' => self::usuario($e->recibido_por),
            'recibido_por_nombre' => self::nombreUsuario($e->recibido_por),
            'monto' => (string) $e->monto,
            'monto_recibido' => self::monto($e->monto_recibido),
            'diferencia_recepcion' => self::monto($e->diferencia_recepcion),
            'diferencia_uuid' => $e->diferencia_id !== null ? DiferenciaCaja::query()->whereKey($e->diferencia_id)->value('uuid') : null,
            'moneda' => $e->moneda,
            'caja_resguardo_uuid' => $e->caja_resguardo_id !== null ? Caja::query()->whereKey($e->caja_resguardo_id)->value('uuid') : null,
            'destino' => $e->destino->value,
            'destino_referencia_uuid' => $e->destino_referencia_uuid,
            'registrada_en' => $e->registrada_en->toIso8601String(),
            'recibida_en' => $e->recibida_en?->toIso8601String(),
            'rechazada_en' => $e->rechazada_en?->toIso8601String(),
            'motivo_rechazo' => $e->motivo_rechazo,
            'desglose_entrega' => $desglose('entrega'),
            'desglose_recepcion' => $desglose('recepcion'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function asignacion(AsignacionCaja $a): array
    {
        return [
            'uuid' => $a->uuid,
            'caja_uuid' => Caja::query()->whereKey($a->caja_id)->value('uuid'),
            'usuario_uuid' => self::usuario($a->usuario_id),
            'rol' => $a->rol->value,
            'vigente_desde' => $a->vigente_desde->toIso8601String(),
            'vigente_hasta' => $a->vigente_hasta?->toIso8601String(),
            'asignado_por_uuid' => self::usuario($a->asignado_por),
            'motivo' => $a->motivo,
            'finalizado_por_uuid' => self::usuario($a->finalizado_por),
            'motivo_fin' => $a->motivo_fin,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function transferencia(TransferenciaCaja $t): array
    {
        return [
            'uuid' => $t->uuid,
            'folio' => $t->folio,
            'estado' => $t->estado->value,
            'monto' => (string) $t->monto,
            'moneda' => $t->moneda,
            'caja_origen_uuid' => Caja::query()->whereKey($t->caja_origen_id)->value('uuid'),
            'caja_destino_uuid' => Caja::query()->whereKey($t->caja_destino_id)->value('uuid'),
            'concepto' => $t->concepto,
            'enviada_en' => $t->enviada_en->toIso8601String(),
            'recibida_en' => $t->recibida_en?->toIso8601String(),
            'rechazada_en' => $t->rechazada_en?->toIso8601String(),
            'motivo_rechazo' => $t->motivo_rechazo,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function arqueo(ArqueoCaja $a): array
    {
        $a->loadMissing('detalle.denominacion');

        return [
            'uuid' => $a->uuid,
            'tipo' => $a->tipo->value,
            'efectivo_esperado' => (string) $a->efectivo_esperado,
            'efectivo_contado' => (string) $a->efectivo_contado,
            'diferencia' => (string) $a->diferencia,
            'contado_por_uuid' => self::usuario($a->contado_por),
            'supervisor_uuid' => self::usuario($a->supervisor_id),
            'registrado_en' => $a->registrado_en->toIso8601String(),
            'conteo' => $a->detalle->map(fn ($d) => [
                'tipo' => $d->denominacion->tipo->value,
                'valor' => (string) $d->denominacion->valor,
                'cantidad' => $d->cantidad,
                'importe' => (string) $d->importe,
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function corte(CorteCaja $c): array
    {
        return [
            'uuid' => $c->uuid,
            'tipo' => $c->tipo->value,
            'numero' => $c->numero,
            'efectivo_esperado' => (string) $c->efectivo_esperado,
            'efectivo_contado' => self::monto($c->efectivo_contado),
            'diferencia' => self::monto($c->diferencia),
            'movimientos_incluidos' => $c->movimientos_incluidos,
            'totales' => $c->totales,
            'registrado_en' => $c->registrado_en->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function diferencia(DiferenciaCaja $d): array
    {
        return [
            'uuid' => $d->uuid,
            'sesion_uuid' => SesionCaja::query()->whereKey($d->sesion_id)->value('uuid'),
            'origen' => $d->origen->value,
            'tipo' => $d->tipo->value,
            'monto' => (string) $d->monto,
            'estado' => $d->estado->value,
            'responsable_uuid' => self::usuario($d->responsable_usuario_id),
            'justificacion' => $d->justificacion,
            'autorizada_por_uuid' => self::usuario($d->autorizada_por),
            'poliza_uuid' => $d->poliza_id !== null ? DB::table('polizas')->where('id', $d->poliza_id)->value('uuid') : null,
            'registrada_en' => $d->registrada_en->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function comprobante(ComprobanteCaja $c, ?int $reimpresion = null): array
    {
        return [
            'uuid' => $c->uuid,
            'tipo' => $c->tipo->value,
            'folio' => $c->folio,
            'emitido_en' => $c->emitido_en->toIso8601String(),
            'reimpresiones' => $c->reimpresiones()->count(),
            'reimpresion' => $reimpresion,
            'leyenda' => $reimpresion !== null ? "REIMPRESIÓN {$reimpresion}" : null,
            'datos' => $c->datos,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function denominacion(Denominacion $d): array
    {
        return ['moneda' => $d->moneda, 'tipo' => $d->tipo->value, 'valor' => (string) $d->valor, 'activa' => $d->activa, 'orden' => $d->orden];
    }

    private static function monto(?BigDecimal $valor): ?string
    {
        return $valor !== null ? (string) $valor : null;
    }

    /** Nombre para mostrar del usuario (nunca correo ni id interno). */
    private static function nombreUsuario(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return self::$nombresUsuario[$id] ??= User::query()->whereKey($id)->value('name');
    }

    private static function usuario(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return self::$uuidsUsuario[$id] ??= User::query()->whereKey($id)->value('uuid');
    }
}
