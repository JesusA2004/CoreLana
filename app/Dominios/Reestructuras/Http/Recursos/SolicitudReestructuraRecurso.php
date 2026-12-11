<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Http\Recursos;

use App\Dominios\Reestructuras\Modelos\HistorialEstadoReestructura;
use App\Dominios\Reestructuras\Modelos\SimulacionReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Models\User;

/** Representación pública (solo uuid; montos como cadena decimal). */
final class SolicitudReestructuraRecurso
{
    /** @return array<string, mixed> */
    public static function resumen(SolicitudReestructura $s): array
    {
        $s->loadMissing('creditos', 'creditoNuevo', 'simulacionVigente', 'persona');

        return [
            'uuid' => $s->uuid,
            'folio' => $s->folio,
            'tipo' => $s->tipo->value,
            'estado' => $s->estado->value,
            'persona' => ['uuid' => $s->persona->uuid, 'nombre' => $s->persona->nombre_completo],
            'creditos' => $s->creditos->map(fn ($c) => ['uuid' => $c->uuid, 'numero_contrato' => $c->numero_contrato, 'estado' => $c->estado->value])->values()->all(),
            'motivo' => $s->motivo,
            'fecha_efectiva' => $s->fecha_efectiva->toDateString(),
            'nuevo_plazo' => $s->nuevo_plazo,
            'nueva_frecuencia' => $s->nueva_frecuencia?->value,
            'nueva_tasa_anual' => $s->nueva_tasa_anual !== null ? (string) $s->nueva_tasa_anual : null,
            'fecha_primer_pago' => $s->fecha_primer_pago?->toDateString(),
            'capitalizar_intereses' => $s->capitalizar_intereses,
            'capitalizar_moratorios' => $s->capitalizar_moratorios,
            'dinero_nuevo' => (string) $s->dinero_nuevo,
            'monto_condonacion' => $s->monto_condonacion !== null ? (string) $s->monto_condonacion : null,
            'categorias_condonacion' => $s->categorias_condonacion ?? [],
            'monto_no_reservado' => (string) $s->monto_no_reservado,
            'evaluacion' => $s->evaluacion,
            'autorizaciones_requeridas' => $s->autorizaciones_requeridas,
            'simulacion_vigente' => $s->simulacionVigente !== null ? self::simulacion($s->simulacionVigente) : null,
            'credito_nuevo' => $s->creditoNuevo !== null ? ['uuid' => $s->creditoNuevo->uuid, 'numero_contrato' => $s->creditoNuevo->numero_contrato] : null,
            'resultado' => $s->resultado,
            'motivo_cierre' => $s->motivo_cierre,
            'aplicado_en' => $s->aplicado_en?->toIso8601String(),
            'creado_en' => $s->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function detalle(SolicitudReestructura $s): array
    {
        $s->loadMissing('historial', 'autorizaciones');
        $usuarios = User::query()->whereIn('id', array_filter([
            $s->solicitado_por, $s->aplicado_por,
            ...$s->autorizaciones->pluck('usuario_id')->all(),
            ...$s->historial->pluck('usuario_id')->all(),
        ]))->pluck('uuid', 'id');

        return self::resumen($s) + [
            'solicitado_por' => $usuarios[$s->solicitado_por] ?? null,
            'aplicado_por' => $s->aplicado_por !== null ? ($usuarios[$s->aplicado_por] ?? null) : null,
            'autorizaciones' => $s->autorizaciones->map(fn ($a) => [
                'uuid' => $a->uuid, 'usuario' => $usuarios[$a->usuario_id] ?? null, 'decision' => $a->decision,
                'comentario' => $a->comentario, 'monto_evaluado' => $a->monto_evaluado !== null ? (string) $a->monto_evaluado : null,
                'en' => $a->created_at?->toIso8601String(),
            ])->values()->all(),
            'historial' => $s->historial->map(fn (HistorialEstadoReestructura $h) => [
                'estado_anterior' => $h->estado_anterior, 'estado_nuevo' => $h->estado_nuevo, 'motivo' => $h->motivo,
                'usuario' => $h->usuario_id !== null ? ($usuarios[$h->usuario_id] ?? null) : null,
                'en' => $h->ocurrido_en->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function simulacion(SimulacionReestructura $sim, bool $completa = false): array
    {
        $r = [
            'uuid' => $sim->uuid,
            'numero' => $sim->numero,
            'fecha' => $sim->fecha->toDateString(),
            'total_liquidacion' => (string) $sim->total_liquidacion,
            'monto_capitalizado' => (string) $sim->monto_capitalizado,
            'nuevo_principal' => (string) $sim->nuevo_principal,
            'costo_restante_anterior' => (string) $sim->costo_restante_anterior,
            'costo_total_nuevo' => (string) $sim->costo_total_nuevo,
            'diferencia' => (string) $sim->diferencia,
            'cat_anterior' => $sim->cat_anterior !== null ? (string) $sim->cat_anterior : null,
            'cat_nuevo' => $sim->cat_nuevo !== null ? (string) $sim->cat_nuevo : null,
            'condiciones_nuevas' => $sim->condiciones_nuevas,
        ];
        if ($completa) {
            $r += ['saldo_actual' => $sim->saldo_actual, 'condiciones_anteriores' => $sim->condiciones_anteriores, 'tabla_nueva' => $sim->tabla_nueva];
        }

        return $r;
    }
}
