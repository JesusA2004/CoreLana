<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Servicios;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Reestructuras\Modelos\RelacionCredito;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;

/**
 * Árbol histórico de un crédito: todos los créditos conectados por relaciones (antecesores que
 * renovó/unificó y sucesores que lo liquidaron), más sus reestructuras del mismo crédito.
 * Recorrido en anchura con tope de nodos (evita ciclos y explosión en datos anómalos).
 */
final class ConsultaRelacionesCreditos
{
    public const MAXIMO_NODOS = 200;

    /** @return array{raiz: string, nodos: list<array<string, mixed>>, relaciones: list<array<string, mixed>>} */
    public function arbol(Credito $credito): array
    {
        $visitados = [$credito->id => true];
        $pendientes = [$credito->id];
        /** @var array<int, RelacionCredito> $aristas */
        $aristas = [];
        while ($pendientes !== [] && count($visitados) < self::MAXIMO_NODOS) {
            $lote = $pendientes;
            $pendientes = [];
            $rels = RelacionCredito::query()->where(fn ($q) => $q->whereIn('credito_origen_id', $lote)->orWhereIn('credito_destino_id', $lote))->orderBy('id')->get();
            foreach ($rels as $r) {
                $aristas[$r->id] = $r;
                foreach ([$r->credito_origen_id, $r->credito_destino_id] as $id) {
                    if (! isset($visitados[$id])) {
                        $visitados[$id] = true;
                        $pendientes[] = $id;
                    }
                }
            }
        }
        $creditos = Credito::query()->whereIn('id', array_keys($visitados))->get()->keyBy('id');
        $solicitudes = SolicitudReestructura::query()->whereIn('id', array_values(array_filter(array_map(fn (RelacionCredito $r) => $r->solicitud_reestructura_id, $aristas))))->get()->keyBy('id');

        $nodos = [];
        foreach ($creditos as $c) {
            $nodos[] = [
                'credito_uuid' => $c->uuid,
                'numero_contrato' => $c->numero_contrato,
                'estado' => $c->estado->value,
                'subestatus' => $c->subestatus,
                'origen_credito' => $c->origen_credito,
                'monto' => (string) $c->monto,
                'fecha_desembolso' => $c->fecha_desembolso?->toDateString(),
                'es_consultado' => $c->id === $credito->id,
            ];
        }
        usort($nodos, fn (array $a, array $b) => [$a['fecha_desembolso'] ?? '9999', $a['numero_contrato']] <=> [$b['fecha_desembolso'] ?? '9999', $b['numero_contrato']]);

        $relaciones = [];
        foreach ($aristas as $r) {
            $relaciones[] = [
                'uuid' => $r->uuid,
                'tipo' => $r->tipo,
                'origen' => $creditos[$r->credito_origen_id]->uuid ?? null,
                'origen_contrato' => $creditos[$r->credito_origen_id]->numero_contrato ?? null,
                'destino' => $creditos[$r->credito_destino_id]->uuid ?? null,
                'destino_contrato' => $creditos[$r->credito_destino_id]->numero_contrato ?? null,
                'fecha' => $r->fecha->toDateString(),
                'monto_cotizado' => (string) $r->monto_cotizado,
                'monto_trasladado' => (string) $r->monto_trasladado,
                'monto_liquidado' => $r->monto_liquidado !== null ? (string) $r->monto_liquidado : null,
                'liquidado_en' => $r->liquidado_en?->toIso8601String(),
                'solicitud_uuid' => ($r->solicitud_reestructura_id !== null ? $solicitudes[$r->solicitud_reestructura_id]->uuid ?? null : null),
                'folio' => ($r->solicitud_reestructura_id !== null ? $solicitudes[$r->solicitud_reestructura_id]->folio ?? null : null),
            ];
        }

        return ['raiz' => $credito->uuid, 'nodos' => $nodos, 'relaciones' => $relaciones];
    }
}
