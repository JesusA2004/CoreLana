<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Escuchas;

use App\Dominios\Pagos\Modelos\ConciliacionPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Servicios\FuentePagosConciliables;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;
use Carbon\CarbonImmutable;

/**
 * tesoreria.movimiento_conciliado / tesoreria.conciliacion_deshecha → conciliaciones_pago de las
 * operaciones tipo 'pago' (idempotente por evento).
 */
final class RegistrarConciliacionPagos
{
    public function handle(EventoOutbox $evento): void
    {
        if ($evento->empresaId === null || ! in_array($evento->tipo, ['tesoreria.movimiento_conciliado', 'tesoreria.conciliacion_deshecha'], true)) {
            return;
        }
        $conciliacion = $evento->carga['conciliacion_uuid'] ?? null;
        $operaciones = $evento->carga['operaciones'] ?? [];
        if (! is_string($conciliacion) || ! is_array($operaciones)) {
            return;
        }
        $uuids = [];
        foreach ($operaciones as $operacion) {
            if (is_array($operacion) && ($operacion['tipo'] ?? null) === FuentePagosConciliables::TIPO && is_string($operacion['uuid'] ?? null)) {
                $uuids[] = $operacion['uuid'];
            }
        }
        if ($uuids === []) {
            return;
        }

        ProcesadorIdempotente::unaVez('pagos.conciliacion', $evento->uuid, function () use ($evento, $conciliacion, $uuids): void {
            $ahora = CarbonImmutable::now();
            foreach (Pago::query()->whereIn('uuid', $uuids)->get(['id']) as $pago) {
                if ($evento->tipo === 'tesoreria.movimiento_conciliado') {
                    ConciliacionPago::query()->firstOrCreate(
                        ['pago_id' => $pago->id, 'conciliacion_bancaria_uuid' => $conciliacion],
                        ['estado' => 'conciliada', 'conciliada_en' => $ahora, 'evento_uuid' => $evento->uuid],
                    );
                } else {
                    ConciliacionPago::query()->where('pago_id', $pago->id)->where('conciliacion_bancaria_uuid', $conciliacion)
                        ->where('estado', 'conciliada')->update(['estado' => 'deshecha', 'deshecha_en' => $ahora]);
                }
            }
        });
    }
}
