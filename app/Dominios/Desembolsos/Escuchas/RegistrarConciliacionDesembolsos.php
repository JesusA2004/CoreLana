<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Escuchas;

use App\Dominios\Desembolsos\Modelos\ConciliacionDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Servicios\FuenteDesembolsosConciliables;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * tesoreria.movimiento_conciliado / tesoreria.conciliacion_deshecha → conciliaciones_desembolso de las
 * operaciones tipo 'desembolso' (idempotente por evento). Una conciliación deshecha solo se desactiva.
 */
final class RegistrarConciliacionDesembolsos
{
    public function handle(EventoOutbox $evento): void
    {
        if ($evento->empresaId === null || ! in_array($evento->tipo, ['tesoreria.movimiento_conciliado', 'tesoreria.conciliacion_deshecha'], true)) {
            return;
        }
        $conciliacionUuid = $evento->carga['conciliacion_uuid'] ?? null;
        $operaciones = $evento->carga['operaciones'] ?? [];
        if (! is_string($conciliacionUuid) || ! is_array($operaciones)) {
            return;
        }
        $uuids = [];
        foreach ($operaciones as $o) {
            if (is_array($o) && ($o['tipo'] ?? null) === FuenteDesembolsosConciliables::TIPO && is_string($o['uuid'] ?? null)) {
                $uuids[] = $o['uuid'];
            }
        }
        if ($uuids === []) {
            return;
        }

        ProcesadorIdempotente::unaVez('desembolsos.conciliacion', $evento->uuid, function () use ($evento, $conciliacionUuid, $uuids): void {
            $conciliacionId = DB::table('conciliaciones_bancarias')->where('empresa_id', $evento->empresaId)->where('uuid', $conciliacionUuid)->value('id');
            if ($conciliacionId === null) {
                return;
            }
            $ahora = CarbonImmutable::now();
            /** @var list<array<string, string>> $movimientos */
            $movimientos = array_values(array_filter((array) ($evento->carga['movimientos'] ?? []), 'is_array'));
            foreach (Desembolso::query()->whereIn('uuid', $uuids)->orderBy('id')->get(['id']) as $d) {
                if ($evento->tipo === 'tesoreria.movimiento_conciliado') {
                    ConciliacionDesembolso::query()->firstOrCreate(
                        ['desembolso_id' => $d->id, 'conciliacion_bancaria_id' => (int) $conciliacionId],
                        ['movimientos' => $movimientos, 'metodo' => mb_substr((string) ($evento->carga['metodo'] ?? 'manual'), 0, 15), 'activa' => true, 'conciliado_en' => $ahora],
                    );
                } else {
                    ConciliacionDesembolso::query()->where('desembolso_id', $d->id)->where('conciliacion_bancaria_id', (int) $conciliacionId)
                        ->where('activa', true)->update(['activa' => false, 'deshecha_en' => $ahora]);
                }
            }
        });
    }
}
