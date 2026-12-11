<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Escuchas;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Servicios\BitacoraSolicitud;
use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * reestructuras.liquidacion_pendiente → agrega a la solicitud de desembolso viva del crédito nuevo los
 * descuentos `liquidacion_credito` de los créditos anteriores (ConsultaLiquidacionesRenovacion).
 * Si la solicitud aún no existe, el alta los incorpora; si ya no está pendiente (o no cuadra), se deja
 * una observación en su historial para que se recotice: el evento nunca se reintenta en bucle.
 */
final class IncorporarLiquidacionesReestructura
{
    public function __construct(
        private readonly ServicioSolicitudesDesembolso $solicitudes,
        private readonly BitacoraSolicitud $bitacora,
    ) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'reestructuras.liquidacion_pendiente' || $evento->empresaId === null) {
            return;
        }
        $nuevo = $evento->carga['credito_nuevo_uuid'] ?? null;
        if (! is_string($nuevo) || $nuevo === '') {
            return;
        }
        ProcesadorIdempotente::unaVez('desembolsos.incorporar_liquidaciones_reestructura', $evento->uuid, function () use ($nuevo): void {
            $creditoId = Credito::query()->where('uuid', $nuevo)->value('id');
            /** @var SolicitudDesembolso|null $s */
            $s = $creditoId === null ? null : SolicitudDesembolso::query()->where('credito_id', $creditoId)
                ->where('estado', '<>', EstadoSolicitudDesembolso::Cancelada->value)->first();
            if ($s === null) {
                return;
            }
            try {
                $this->solicitudes->incorporarLiquidacionesReestructura($s);
            } catch (ErrorDesembolso $e) {
                $this->bitacora->evento($s->fresh() ?? $s, 'observacion', 'liquidacion_reestructura_no_incorporada', $e->getMessage(), null, ['motivo' => $e->motivo]);
            }
        });
    }
}
