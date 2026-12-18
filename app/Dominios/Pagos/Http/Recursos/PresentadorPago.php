<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Http\Recursos;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Pagos\Datos\ResultadoPago;
use App\Dominios\Pagos\Modelos\ImportacionPago;
use App\Dominios\Pagos\Modelos\LoteDocumentosPago;
use App\Dominios\Pagos\Modelos\MedioPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\Recibo;
use App\Dominios\Pagos\Modelos\ReversoPago;
use App\Models\User;

/**
 * Representación JSON de Pagos: solo uuid públicos (nunca id interno), montos como cadena.
 */
final class PresentadorPago
{
    /** @return array<string, mixed> */
    public static function pago(Pago $p, bool $detalle = false): array
    {
        $credito = $p->credito_id !== null ? Credito::query()->whereKey($p->credito_id)->first(['id', 'uuid', 'numero_contrato']) : null;
        $datos = [
            'uuid' => $p->uuid,
            'folio' => $p->folio,
            'estado' => $p->estado->value,
            'credito' => $credito === null ? null : ['uuid' => $credito->uuid, 'numero_contrato' => $credito->numero_contrato],
            'numero_contrato_capturado' => $p->numero_contrato_capturado,
            'monto' => (string) $p->monto,
            'monto_aplicado' => $p->monto_aplicado !== null ? (string) $p->monto_aplicado : null,
            'excedente' => $p->excedente !== null ? (string) $p->excedente : null,
            'saldo_a_favor' => $p->saldo_a_favor !== null ? (string) $p->saldo_a_favor : null,
            'saldo_anterior' => $p->saldo_anterior !== null ? (string) $p->saldo_anterior : null,
            'saldo_posterior' => $p->saldo_posterior !== null ? (string) $p->saldo_posterior : null,
            'moneda' => $p->moneda,
            'canal' => $p->canal->value,
            'medio' => MedioPago::query()->whereKey($p->medio_pago_id)->value('codigo'),
            'operacion' => $p->operacion,
            'fecha_valor' => $p->fecha_valor->toDateString(),
            'registrado_en' => $p->registrado_en->toIso8601String(),
            'aplicado_en' => $p->aplicado_en?->toIso8601String(),
            'extemporaneo' => $p->extemporaneo,
            'origen_offline_uuid' => $p->origen_offline_uuid,
            'referencia' => $p->referencia,
            'referencia_externa' => $p->referencia_externa,
            'folio_ticket' => $p->folio_ticket,
            'observaciones' => $p->observaciones,
        ];
        if ($detalle) {
            $datos['aplicaciones'] = $p->aplicaciones()->orderBy('id')->get()->map(fn ($a) => [
                'numero_cuota' => $a->numero_cuota,
                'fecha_cuota' => $a->fecha_cuota?->toDateString(),
                'categoria' => $a->categoria,
                'codigo_concepto' => $a->codigo_concepto,
                'monto' => (string) $a->monto,
                'clase_transaccion' => $a->clase_transaccion,
                'es_pago_adelantado' => $a->es_pago_adelantado,
                'es_excedente' => $a->es_excedente,
                'tramo' => $a->tramo,
            ])->all();
            $datos['kpi'] = [
                'gestor_vigente' => self::usuario($p->gestor_vigente_id),
                'gestor_operativo' => self::usuario($p->gestor_operativo_id),
                'en_cobertura' => $p->cobertura_id !== null,
            ];
        }

        return $datos;
    }

    /** @return array<string, mixed> */
    public static function resultado(ResultadoPago $r): array
    {
        return self::pago($r->pago) + [
            'repetido' => $r->repetido,
            'recibo' => $r->reciboUuid === null ? null : ['uuid' => $r->reciboUuid, 'folio' => $r->reciboFolio],
        ];
    }

    /** @return array<string, mixed> */
    public static function recibo(Recibo $r): array
    {
        return [
            'uuid' => $r->uuid,
            'folio' => $r->folio,
            'monto' => (string) $r->monto,
            'emitido_en' => $r->emitido_en->toIso8601String(),
            'pdf_disponible' => $r->pdf_ruta !== null,
            'pdf_sha256' => $r->pdf_sha256,
            'datos' => $r->datos,
        ];
    }

    /** @return array<string, mixed> */
    public static function reverso(ReversoPago $r): array
    {
        return [
            'uuid' => $r->uuid,
            'folio' => $r->folio,
            'pago_uuid' => Pago::query()->whereKey($r->pago_id)->value('uuid'),
            'monto' => (string) $r->monto,
            'motivo' => $r->motivo,
            'estado' => $r->estado->value,
            'solicitado_por' => self::usuario($r->solicitado_por),
            'autorizado_por' => self::usuario($r->autorizado_por),
            'registrado_en' => $r->registrado_en?->toIso8601String(),
            'observaciones' => $r->observaciones,
        ];
    }

    /** @return array<string, mixed> */
    public static function importacion(ImportacionPago $i): array
    {
        return [
            'uuid' => $i->uuid,
            'nombre_archivo' => $i->nombre_archivo,
            'formato' => $i->formato,
            'estado' => $i->estado->value,
            'total_filas' => $i->total_filas,
            'filas_validas' => $i->filas_validas,
            'filas_invalidas' => $i->filas_invalidas,
            'procesadas' => $i->procesadas,
            'aplicadas' => $i->aplicadas,
            'en_revision' => $i->en_revision,
            'monto_total' => (string) $i->monto_total,
            'progreso' => $i->progreso(),
            'error' => $i->error,
        ];
    }

    /** @return array<string, mixed> */
    public static function lote(LoteDocumentosPago $l): array
    {
        return [
            'uuid' => $l->uuid,
            'tipo' => $l->tipo,
            'estado' => $l->estado->value,
            'total' => $l->total,
            'procesados' => $l->procesados,
            'progreso' => $l->total === 0 ? 100 : intdiv($l->procesados * 100, $l->total),
            'disponible' => $l->ruta_zip !== null,
            'error' => $l->error,
        ];
    }

    /** @return array<string, mixed> */
    public static function medio(MedioPago $m): array
    {
        return [
            'uuid' => $m->uuid, 'codigo' => $m->codigo, 'nombre' => $m->nombre, 'tipo' => $m->tipo->value,
            'requiere_caja' => $m->requiere_caja, 'requiere_referencia' => $m->requiere_referencia,
            'cuenta_contable' => $m->cuenta_contable, 'activo' => $m->activo,
        ];
    }

    /** @return array{uuid: string, nombre: string}|null */
    private static function usuario(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $u = User::query()->find($id, ['id', 'uuid', 'name']);

        return $u === null ? null : ['uuid' => (string) $u->uuid, 'nombre' => (string) $u->name];
    }
}
