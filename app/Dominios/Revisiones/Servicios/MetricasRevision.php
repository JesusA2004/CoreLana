<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Servicios;

use App\Dominios\Revisiones\Enums\EstadoCasoRevision;
use App\Dominios\Revisiones\Modelos\CasoRevision;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Métricas de la bandeja sobre la consulta ya restringida por visibilidad:
 *  - abiertos por tipo (vigentes, vencidos, asignados, monto total);
 *  - antigüedad de los vigentes por tramo (<4 h, 4–24 h, 1–3 días, >3 días);
 *  - tiempo medio de resolución por persona y por tipo en el periodo (desde que quedó pendiente).
 */
final class MetricasRevision
{
    /**
     * @param  Builder<CasoRevision>  $visibles
     * @return array<string, mixed>
     */
    public function calcular(Builder $visibles, CarbonImmutable $desde, CarbonImmutable $hasta, ?CarbonImmutable $ahora = null): array
    {
        $ahora ??= CarbonImmutable::now();
        $vigentes = (clone $visibles)->whereIn('estado', EstadoCasoRevision::vigentes());

        $porTipo = (clone $vigentes)->toBase()->groupBy('tipo')->orderBy('tipo')
            ->selectRaw("tipo, count(*) AS abiertos, count(*) FILTER (WHERE vence_en <= ?) AS vencidos,
                count(*) FILTER (WHERE estado = 'asignado') AS asignados, COALESCE(sum(monto), 0)::numeric(24,2)::text AS monto", [$ahora])
            ->get()->map(fn ($f) => [
                'tipo' => (string) $f->tipo, 'abiertos' => (int) $f->abiertos, 'vencidos' => (int) $f->vencidos,
                'asignados' => (int) $f->asignados, 'monto' => (string) $f->monto,
            ])->values()->all();

        $tramos = (clone $vigentes)->toBase()->selectRaw("
                count(*) FILTER (WHERE ocurrido_en > ?::timestamptz - interval '4 hours') AS menos_4h,
                count(*) FILTER (WHERE ocurrido_en <= ?::timestamptz - interval '4 hours' AND ocurrido_en > ?::timestamptz - interval '24 hours') AS de_4_a_24h,
                count(*) FILTER (WHERE ocurrido_en <= ?::timestamptz - interval '24 hours' AND ocurrido_en > ?::timestamptz - interval '72 hours') AS de_1_a_3d,
                count(*) FILTER (WHERE ocurrido_en <= ?::timestamptz - interval '72 hours') AS mas_3d,
                COALESCE(round(EXTRACT(EPOCH FROM (?::timestamptz - min(ocurrido_en))) / 3600), 0) AS horas_mas_antiguo",
            [$ahora, $ahora, $ahora, $ahora, $ahora, $ahora, $ahora])->first();

        $resueltos = (clone $visibles)->where('estado', EstadoCasoRevision::Resuelto->value)->whereNotNull('resuelto_por')
            ->where('resuelto_en', '>=', $desde)->where('resuelto_en', '<', $hasta);

        $porPersona = (clone $resueltos)->toBase()->join('users as u', 'u.id', '=', 'casos_revision.resuelto_por')
            ->groupBy('u.uuid')->orderBy('u.uuid')
            ->selectRaw('u.uuid AS usuario_uuid, count(*) AS resueltos,
                round(avg(EXTRACT(EPOCH FROM (resuelto_en - ocurrido_en))) / 60) AS minutos_promedio,
                count(*) FILTER (WHERE resuelto_en > vence_en) AS fuera_de_sla')
            ->get()->map(fn ($f) => [
                'usuario_uuid' => (string) $f->usuario_uuid, 'resueltos' => (int) $f->resueltos,
                'minutos_promedio_resolucion' => (int) $f->minutos_promedio, 'fuera_de_sla' => (int) $f->fuera_de_sla,
            ])->values()->all();

        $resueltosPorTipo = (clone $resueltos)->toBase()->groupBy('tipo')->orderBy('tipo')
            ->selectRaw('tipo, count(*) AS resueltos, round(avg(EXTRACT(EPOCH FROM (resuelto_en - ocurrido_en))) / 60) AS minutos_promedio')
            ->get()->map(fn ($f) => ['tipo' => (string) $f->tipo, 'resueltos' => (int) $f->resueltos, 'minutos_promedio_resolucion' => (int) $f->minutos_promedio])
            ->values()->all();

        $descartados = (clone $visibles)->where('estado', EstadoCasoRevision::Descartado->value)
            ->where('resuelto_en', '>=', $desde)->where('resuelto_en', '<', $hasta)->count();

        return [
            'calculado_en' => $ahora->toIso8601String(),
            'periodo' => ['desde' => $desde->toIso8601String(), 'hasta' => $hasta->toIso8601String()],
            'abiertos_por_tipo' => $porTipo,
            'antiguedad' => [
                'menos_4h' => (int) ($tramos->menos_4h ?? 0),
                'de_4_a_24h' => (int) ($tramos->de_4_a_24h ?? 0),
                'de_1_a_3d' => (int) ($tramos->de_1_a_3d ?? 0),
                'mas_3d' => (int) ($tramos->mas_3d ?? 0),
                'horas_mas_antiguo' => (int) ($tramos->horas_mas_antiguo ?? 0),
            ],
            'resolucion_por_persona' => $porPersona,
            'resolucion_por_tipo' => $resueltosPorTipo,
            'descartados' => $descartados,
        ];
    }
}
