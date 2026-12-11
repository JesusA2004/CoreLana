<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Modelos\HistorialEstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;

/**
 * Transiciones de la máquina de estados (con historial inmutable, auditoría y outbox
 * `desembolsos.solicitud_<estado>`) y observaciones sobre la solicitud. Requiere la fila bloqueada.
 */
final class BitacoraSolicitud
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $datos
     * @param  array<string, mixed>  $cambios  atributos adicionales que se guardan junto con el estado
     */
    public function transicion(SolicitudDesembolso $s, EstadoSolicitudDesembolso $destino, ?int $usuarioId, ?string $motivo = null, array $datos = [], array $cambios = []): void
    {
        $origen = $s->estado;
        if (! $origen->puedeIrA($destino)) {
            throw ErrorDesembolso::estadoInvalido($origen->value, 'llevar a '.$destino->value);
        }
        $s->forceFill($cambios + ['estado' => $destino])->save();
        HistorialEstadoSolicitudDesembolso::query()->create([
            'solicitud_desembolso_id' => $s->id,
            'evento' => 'transicion',
            'estado_anterior' => $origen->value,
            'estado_nuevo' => $destino->value,
            'motivo' => $motivo !== null ? mb_substr($motivo, 0, 500) : null,
            'datos' => $datos === [] ? null : $datos,
            'usuario_id' => $usuarioId,
        ]);
        $this->auditoria->registrar('desembolsos.solicitud.'.$destino->value, $s, ['estado' => $origen->value], ['estado' => $destino->value], $datos === [] ? null : $datos);
        $this->outbox->registrar('desembolsos.solicitud_'.$destino->value, 'solicitud_desembolso', $s->id, [
            'solicitud_desembolso_uuid' => $s->uuid,
            'folio' => $s->folio,
            'estado_anterior' => $origen->value,
            'estado' => $destino->value,
            'monto_credito' => (string) $s->monto_credito,
            'neto_a_entregar' => (string) $s->neto_a_entregar,
            'metodo' => $s->metodo->value,
            'sucursal_id' => $s->sucursal_id,
            'usuario_id' => $usuarioId,
        ]);
    }

    /**
     * Evento sin cambio de estado (rechazo por bloqueo, observación operativa, autorización parcial).
     *
     * @param  array<string, mixed>  $datos
     */
    public function evento(SolicitudDesembolso $s, string $evento, string $codigo, string $mensaje, ?int $usuarioId, array $datos = []): void
    {
        HistorialEstadoSolicitudDesembolso::query()->create([
            'solicitud_desembolso_id' => $s->id,
            'evento' => $evento,
            'estado_anterior' => $s->estado->value,
            'estado_nuevo' => $s->estado->value,
            'motivo' => mb_substr($codigo.': '.$mensaje, 0, 500),
            'datos' => $datos === [] ? null : $datos,
            'usuario_id' => $usuarioId,
        ]);
        if ($evento !== 'autorizacion_parcial') {
            $observaciones = $s->observaciones;
            $observaciones[] = ['codigo' => $codigo, 'mensaje' => mb_substr($mensaje, 0, 300), 'en' => CarbonImmutable::now()->toIso8601String()];
            $s->forceFill(['observaciones' => $observaciones])->save();
        }
    }
}
