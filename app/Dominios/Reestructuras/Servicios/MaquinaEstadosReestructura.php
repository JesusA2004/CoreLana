<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Servicios;

use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\HistorialEstadoReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Transiciones validadas de la solicitud + historial inmutable + auditoría + outbox
 * `reestructuras.solicitud_<estado>` en la misma transacción.
 */
final class MaquinaEstadosReestructura
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $cambios  columnas adicionales de la solicitud
     * @param  array<string, mixed>  $carga  datos extra del evento
     */
    public function cambiar(SolicitudReestructura $s, EstadoSolicitudReestructura $destino, ?string $motivo, ?int $usuarioId, array $cambios = [], array $carga = []): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Las transiciones de reestructura deben ejecutarse dentro de una transacción.');
        }
        $origen = $s->estado;
        if (! $origen->puedePasarA($destino)) {
            throw ErrorReestructura::transicionInvalida($origen->value, $destino->value);
        }
        $s->forceFill($cambios + ['estado' => $destino])->save();
        $this->historial($s, $origen->value, $destino->value, $motivo, $usuarioId);

        $this->auditoria->registrar('reestructuras.solicitud.'.$destino->value, $s, ['estado' => $origen->value], ['estado' => $destino->value], array_filter(['motivo' => $motivo, 'tipo' => $s->tipo->value]));
        $this->outbox->registrar('reestructuras.solicitud_'.$destino->value, 'solicitud_reestructura', $s->id, [
            'solicitud_uuid' => $s->uuid,
            'folio' => $s->folio,
            'tipo' => $s->tipo->value,
            'estado_anterior' => $origen->value,
            'estado' => $destino->value,
            'sucursal_id' => $s->sucursal_id,
        ] + $carga);
    }

    public function historial(SolicitudReestructura $s, ?string $anterior, string $nuevo, ?string $motivo, ?int $usuarioId): void
    {
        HistorialEstadoReestructura::query()->create([
            'solicitud_reestructura_id' => $s->id,
            'estado_anterior' => $anterior,
            'estado_nuevo' => $nuevo,
            'motivo' => $motivo !== null ? mb_substr($motivo, 0, 1000) : null,
            'usuario_id' => $usuarioId,
            'ocurrido_en' => Carbon::now(),
        ]);
    }
}
