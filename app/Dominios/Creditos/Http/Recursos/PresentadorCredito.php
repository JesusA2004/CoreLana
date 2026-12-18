<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Http\Recursos;

use App\Dominios\Creditos\Modelos\AsignacionCartera;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\MovimientoCredito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Modelos\TraspasoCartera;
use App\Dominios\Creditos\Modelos\VersionCondicionesCredito;
use App\Dominios\Creditos\Servicios\ServicioPagoSostenido;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Representación pública (API v1): solo uuid, montos como cadena decimal, fechas Y-m-d / ISO-8601.
 */
final class PresentadorCredito
{
    /** @return array<string, mixed> */
    public static function credito(Credito $c, bool $detalle = false): array
    {
        $refs = self::referencias($c);
        $datos = [
            'uuid' => $c->uuid,
            'numero_contrato' => $c->numero_contrato,
            'estado' => $c->estado->value,
            'subestatus' => $c->subestatus,
            'cliente' => ['uuid' => $refs['cliente_uuid'], 'numero_cliente' => $refs['numero_cliente'], 'nombre' => $refs['nombre']],
            'sucursal' => ['uuid' => $refs['sucursal_uuid'], 'nombre' => $refs['sucursal_nombre']],
            'producto' => ['uuid' => $refs['producto_uuid'], 'nombre' => $refs['producto_nombre']],
            'ruta_uuid' => $refs['ruta_uuid'],
            'gestor_uuid' => $refs['gestor_uuid'],
            'monto' => (string) $c->monto,
            'tasa_anual' => (string) $c->tasa_anual,
            'frecuencia' => $c->frecuencia->value,
            'plazo' => $c->plazo,
            'ciclo' => $c->ciclo,
            'tipo_cliente' => $c->tipo_cliente,
            'origen_credito' => $c->origen_credito,
            'fecha_desembolso' => $c->fecha_desembolso?->toDateString(),
            'fecha_vencimiento' => $c->fecha_vencimiento?->toDateString(),
            'fecha_liquidacion' => $c->fecha_liquidacion?->toDateString(),
            'saldo' => $c->saldo !== null ? self::saldo($c->saldo) : null,
            'pago_sostenido' => [
                'requerido' => $c->pago_sostenido_requerido,
                'motivo' => $c->pago_sostenido_motivo,
                'desde' => $c->pago_sostenido_desde?->toDateString(),
                'pagos_consecutivos' => $c->pagos_sostenidos_consecutivos,
                'alcanzado' => $c->pago_sostenido_alcanzado_en !== null,
                'alcanzado_en' => $c->pago_sostenido_alcanzado_en?->toDateString(),
                'pendiente' => $c->pago_sostenido_requerido && $c->pago_sostenido_alcanzado_en === null,
            ],
        ];
        if ($detalle) {
            // Pago sostenido con los umbrales de la política vigente (Regulatorio / Riesgos).
            $datos['pago_sostenido'] = app(ServicioPagoSostenido::class)->estado($c);
            $datos += [
                'principal' => (string) $c->principal,
                'desembolso_neto' => (string) $c->desembolso_neto,
                'tasa_moratoria_anual' => (string) $c->tasa_moratoria_anual,
                'periodos_gracia' => $c->periodos_gracia,
                'metodo_amortizacion' => $c->metodo_amortizacion,
                'convencion_dias' => $c->convencion_dias,
                'dias_tolerancia' => $c->dias_tolerancia,
                'fecha_primer_pago' => $c->fecha_primer_pago?->toDateString(),
                'fecha_traspaso_vencida' => $c->fecha_traspaso_vencida?->toDateString(),
                'etiquetas' => $c->etiquetas,
                'saldos_por_concepto' => DB::table('saldos_credito_conceptos')->where('credito_id', $c->id)->orderBy('categoria')
                    ->get(['categoria', 'total', 'pagado', 'condonado', 'ajustado', 'saldo', 'pendiente', 'atrasado'])
                    ->map(fn ($f) => array_map(fn ($v) => (string) $v, (array) $f))->all(),
            ];
        }

        return $datos;
    }

    /** @return array<string, mixed> */
    public static function saldo(SaldoCredito $s): array
    {
        $r = [];
        foreach (SaldoCredito::MONTOS as $m) {
            $r[$m] = (string) $s->getAttribute($m);
        }

        return $r + [
            'saldo_liquidar' => $s->saldo_liquidar !== null ? (string) $s->saldo_liquidar : null,
            'calculado_al' => $s->calculado_al->toDateString(),
            'cuotas_totales' => $s->cuotas_totales,
            'cuotas_pagadas' => $s->cuotas_pagadas,
            'cuotas_vencidas' => $s->cuotas_vencidas,
            'cuotas_pendientes' => $s->cuotas_pendientes,
            'numero_siguiente_pago' => $s->numero_siguiente_pago,
            'fecha_siguiente_pago' => $s->fecha_siguiente_pago?->toDateString(),
            'fecha_ultimo_pago' => $s->fecha_ultimo_pago?->toDateString(),
            'monto_ultimo_pago' => $s->monto_ultimo_pago !== null ? (string) $s->monto_ultimo_pago : null,
            'dias_vencido' => $s->dias_vencido,
            'dias_atraso' => $s->dias_atraso,
            'dias_mora' => $s->dias_mora,
            'tramo_mora' => $s->tramo_mora,
        ];
    }

    /** @return array<string, mixed> */
    public static function cuota(Cuota $c): array
    {
        $conceptos = [];
        $saldo = '0.00';
        foreach ($c->conceptos as $cc) {
            $conceptos[] = [
                'categoria' => $cc->categoria->value,
                'codigo' => $cc->codigo,
                'programado' => (string) $cc->monto_programado,
                'exigible' => (string) $cc->exigible,
                'pagado' => (string) $cc->pagado,
                'condonado' => (string) $cc->condonado,
                'ajustado' => (string) $cc->ajustado,
                'saldo' => (string) $cc->saldo,
            ];
            $saldo = (string) BigDecimal::of($saldo)->plus($cc->saldo);
        }

        return [
            'uuid' => $c->uuid,
            'numero' => $c->numero,
            'fecha_inicio' => $c->fecha_inicio->toDateString(),
            'fecha_vencimiento' => $c->fecha_vencimiento->toDateString(),
            'fecha_limite' => $c->fecha_limite->toDateString(),
            'dias' => $c->dias,
            'saldo_capital_inicial' => (string) $c->saldo_capital_inicial,
            'saldo_capital_final' => (string) $c->saldo_capital_final,
            'monto_programado' => (string) $c->monto_programado,
            'saldo' => $saldo,
            'estado' => $c->estado->value,
            'vigente' => $c->vigente,
            'pagada_en' => $c->pagada_en?->toDateString(),
            'conceptos' => $conceptos,
        ];
    }

    /**
     * Regla de tasa aplicada sin exponer ids internos: `uuid` de la regla de Productos cuando se
     * guardó su uuid (o un id numérico heredado que se traduce), `clave` para orígenes sin regla
     * ('reestructura', migración, etc.).
     *
     * @return array{uuid: string|null, clave: string|null, descripcion: string|null}
     */
    public static function reglaTasa(?string $valor, ?string $descripcion): array
    {
        $uuid = null;
        $clave = null;
        if ($valor !== null && $valor !== '') {
            if (Str::isUuid($valor)) {
                $uuid = $valor;
            } elseif (ctype_digit($valor)) {
                $uuid = DB::table('reglas_tasa')->where('id', (int) $valor)->value('uuid');
            } else {
                $clave = $valor;
            }
        }

        return ['uuid' => $uuid, 'clave' => $clave, 'descripcion' => $descripcion];
    }

    /** @return array<string, mixed> */
    public static function version(VersionCondicionesCredito $v): array
    {
        return [
            'uuid' => $v->uuid,
            'numero' => $v->numero,
            'motivo' => $v->motivo,
            'fecha_inicio' => $v->fecha_inicio->toDateString(),
            'saldo_capital_inicial' => (string) $v->saldo_capital_inicial,
            'tasa_anual' => (string) $v->tasa_anual,
            'regla_tasa' => self::reglaTasa($v->regla_tasa_id, $v->regla_tasa_descripcion),
            'numero_cuotas' => $v->numero_cuotas,
            'cuota_total' => $v->cuota_total !== null ? (string) $v->cuota_total : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function movimiento(MovimientoCredito $m): array
    {
        return [
            'uuid' => $m->uuid,
            'tipo' => $m->tipo->value,
            'clase_transaccion' => $m->clase_transaccion?->value,
            'operacion' => $m->operacion,
            'monto' => (string) $m->monto,
            'monto_aplicado' => (string) $m->monto_aplicado,
            'excedente' => (string) $m->excedente,
            'fecha_valor' => $m->fecha_valor->toDateString(),
            'registrado_en' => $m->registrado_en->toIso8601String(),
            'origen' => ['tipo' => $m->origen_tipo, 'uuid' => $m->origen_uuid],
            'reversado' => DB::table('movimientos_credito')->where('movimiento_reversado_id', $m->id)->exists(),
            'motivo' => $m->motivo,
            'dias_atraso_contrato' => $m->dias_atraso_contrato,
            'observaciones' => $m->metadatos['observaciones'] ?? [],
            'detalles' => $m->detalles->map(fn ($d) => [
                'categoria' => $d->categoria,
                'efecto' => $d->efecto,
                'monto' => (string) $d->monto,
                'es_pago_adelantado' => $d->es_pago_adelantado,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function traspaso(TraspasoCartera $t): array
    {
        $u = fn (?int $id) => $id === null ? null : DB::table('users')->where('id', $id)->value('uuid');
        $r = fn (?int $id) => $id === null ? null : DB::table('rutas')->where('id', $id)->value('uuid');

        return [
            'uuid' => $t->uuid,
            'folio' => $t->folio,
            'estado' => $t->estado->value,
            'criterio' => $t->criterio->value,
            'filtro' => $t->filtro,
            'tipo_motivo' => $t->tipo_motivo,
            'motivo' => $t->motivo,
            'origen_usuario_uuid' => $u($t->origen_usuario_id),
            'origen_ruta_uuid' => $r($t->origen_ruta_id),
            'destino_usuario_uuid' => $u($t->destino_usuario_id),
            'destino_ruta_uuid' => $r($t->destino_ruta_id),
            'creado_por_uuid' => $u($t->creado_por),
            'autorizado_por_uuid' => $u($t->autorizado_por),
            'progreso' => [
                'total' => $t->total_creditos,
                'procesados' => $t->procesados,
                'omitidos' => $t->omitidos,
                'porcentaje' => $t->total_creditos > 0 ? intdiv(($t->procesados + $t->omitidos) * 100, $t->total_creditos) : 0,
            ],
            // Sondeo del avance de un traspaso en cola (GET devuelve `progreso` actualizado).
            'progreso_url' => '/api/v1/creditos/traspasos/'.$t->uuid,
            'validado_en' => $t->validado_en?->toIso8601String(),
            'autorizado_en' => $t->autorizado_en?->toIso8601String(),
            'ejecutado_en' => $t->ejecutado_en?->toIso8601String(),
            'error' => $t->error,
        ];
    }

    /** @return array<string, mixed> */
    public static function asignacion(AsignacionCartera $a, Credito $c): array
    {
        return [
            'uuid' => $a->uuid,
            'credito_uuid' => $c->uuid,
            'numero_contrato' => $c->numero_contrato,
            'rol' => $a->rol->value,
            'usuario_uuid' => DB::table('users')->where('id', $a->usuario_id)->value('uuid'),
            'vigente_desde' => $a->vigente_desde->toIso8601String(),
            'pendiente_traspaso_desde' => $a->pendiente_traspaso_desde?->toIso8601String(),
            'motivo_pendiente' => $a->motivo_pendiente,
        ];
    }

    /** @return array<string, string|null> */
    private static function referencias(Credito $c): array
    {
        $f = DB::table('creditos as c')
            ->join('clientes as cl', 'cl.id', '=', 'c.cliente_id')
            ->join('personas as p', 'p.id', '=', 'c.persona_id')
            ->join('sucursales as s', 's.id', '=', 'c.sucursal_id')
            ->join('productos_crediticios as pr', 'pr.id', '=', 'c.producto_crediticio_id')
            ->leftJoin('rutas as r', 'r.id', '=', 'c.ruta_id')
            ->leftJoin('asignaciones_cartera as a', function ($j) {
                $j->on('a.credito_id', '=', 'c.id')->where('a.rol', 'titular')->whereNull('a.vigente_hasta');
            })
            ->leftJoin('users as u', 'u.id', '=', 'a.usuario_id')
            ->where('c.id', $c->id)
            ->first(['cl.uuid as cliente_uuid', 'cl.numero_cliente', 'p.nombre_completo as nombre', 's.uuid as sucursal_uuid', 's.nombre as sucursal_nombre',
                'pr.uuid as producto_uuid', 'pr.nombre as producto_nombre', 'r.uuid as ruta_uuid', 'u.uuid as gestor_uuid']);

        return array_map(fn ($v) => $v === null ? null : (string) $v, (array) $f);
    }
}
