<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Http\Recursos;

use App\Dominios\Revisiones\Modelos\CasoRevision;
use App\Dominios\Revisiones\Modelos\HistorialCasoRevision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Representación pública de un caso: uuids (nunca ids internos), montos como cadena, fechas ISO-8601.
 */
final class PresentadorCaso
{
    /** @return array<string, mixed> */
    public static function caso(CasoRevision $c, ?CarbonImmutable $ahora = null): array
    {
        $ahora ??= CarbonImmutable::now();
        $sucursal = self::sucursal($c->sucursal_id);

        return [
            'uuid' => $c->uuid,
            'tipo' => $c->tipo,
            'fuente_uuid' => $c->fuente_uuid,
            'estado' => $c->estado->value,
            'prioridad' => $c->prioridad,
            'motivo' => $c->motivo,
            'resumen' => $c->resumen,
            'monto' => $c->monto === null ? null : (string) $c->monto,
            'sucursal_uuid' => $sucursal['uuid'] ?? null,
            'sucursal' => $sucursal['nombre'] ?? null,
            'ruta_uuid' => $c->ruta_id === null ? null : (string) DB::table('rutas')->where('id', $c->ruta_id)->value('uuid'),
            'generado_por_uuid' => self::usuario($c->generado_por),
            'asignado_a_uuid' => self::usuario($c->asignado_a),
            'asignado_en' => $c->asignado_en?->toIso8601String(),
            'ocurrido_en' => $c->ocurrido_en->toIso8601String(),
            'antiguedad_minutos' => (int) floor(max(0, $c->ocurrido_en->diffInSeconds($c->resuelto_en ?? $ahora)) / 60),
            'vence_en' => $c->vence_en->toIso8601String(),
            'vencido' => $c->vencido($ahora),
            'nivel_escalamiento' => $c->nivel_escalamiento,
            'resuelto_por_uuid' => self::usuario($c->resuelto_por),
            'resuelto_en' => $c->resuelto_en?->toIso8601String(),
            'accion_resolucion' => $c->accion_resolucion,
            'motivo_descarte' => $c->motivo_descarte,
            'referencias' => (object) $c->referencias,
        ];
    }

    /** @return array<string, mixed> */
    public static function historial(HistorialCasoRevision $h): array
    {
        return [
            'evento' => $h->evento,
            'estado_anterior' => $h->estado_anterior,
            'estado_nuevo' => $h->estado_nuevo,
            'usuario_uuid' => self::usuario($h->usuario_id),
            'datos' => (object) ($h->datos ?? []),
            'ocurrido_en' => $h->ocurrido_en->toIso8601String(),
        ];
    }

    public static function usuario(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return (string) DB::table('users')->where('id', $id)->value('uuid');
    }

    /** @return array{uuid: string, nombre: string}|null */
    private static function sucursal(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $s = DB::table('sucursales')->where('id', $id)->first(['uuid', 'nombre']);

        return $s === null ? null : ['uuid' => (string) $s->uuid, 'nombre' => (string) $s->nombre];
    }
}
