<?php

namespace App\Dominios\Originacion\Consultas;

use App\Dominios\Originacion\Modelos\RechazoSolicitud;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Models\User;

/**
 * Historial de rechazos de una PERSONA en la empresa (para mostrarlo cuando vuelve a solicitar).
 */
final class ConsultaHistorialRechazos
{
    /**
     * @return list<array{rechazo_uuid: string, solicitud_uuid: string|null, folio: string|null, categoria: string, motivo: string|null, comentario: string, instancia: string, estado_al_rechazar: string, rechazado_por: string|null, rechazado_en: string}>
     */
    public function dePersona(int $personaId, ?int $excluirSolicitudId = null): array
    {
        $filas = RechazoSolicitud::query()->where('persona_id', $personaId)
            ->when($excluirSolicitudId !== null, fn ($q) => $q->where('solicitud_credito_id', '<>', $excluirSolicitudId))
            ->orderByDesc('rechazado_en')->orderByDesc('id')->get();
        $solicitudes = SolicitudCredito::query()->whereIn('id', $filas->pluck('solicitud_credito_id'))->get(['id', 'uuid', 'folio'])->keyBy('id');
        $usuarios = User::query()->whereIn('id', $filas->pluck('rechazado_por')->filter())->pluck('uuid', 'id');

        $resultado = [];
        foreach ($filas as $r) {
            $s = $solicitudes->get($r->solicitud_credito_id);
            $resultado[] = [
                'rechazo_uuid' => $r->uuid,
                'solicitud_uuid' => $s?->uuid,
                'folio' => $s?->folio,
                'categoria' => $r->categoria,
                'motivo' => $r->motivo_clave,
                'comentario' => $r->comentario,
                'instancia' => $r->instancia,
                'estado_al_rechazar' => $r->estado_al_rechazar,
                'rechazado_por' => $r->rechazado_por === null ? null : (string) $usuarios->get($r->rechazado_por),
                'rechazado_en' => $r->rechazado_en->toIso8601String(),
            ];
        }

        return $resultado;
    }
}
