<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Escuchas;

use App\Dominios\Cobranza\Servicios\EvaluadorCumplimiento;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;
use Illuminate\Support\Facades\DB;

/**
 * creditos.pago_aplicado_credito | creditos.aplicacion_reversada | pagos.pago_aplicado | pagos.pago_reversado
 * → reevalúa promesas pendientes y convenios vigentes del crédito contra los pagos reales (no suma importes
 * del evento: varios eventos del mismo pago no cuentan doble). Una vez por evento (ProcesadorIdempotente).
 */
final class EvaluarCumplimientoPorPago
{
    public const TIPOS = ['creditos.pago_aplicado_credito', 'creditos.aplicacion_reversada', 'pagos.pago_aplicado', 'pagos.pago_reversado'];

    public function __construct(private readonly EvaluadorCumplimiento $evaluador) {}

    public function handle(EventoOutbox $evento): void
    {
        if (! in_array($evento->tipo, self::TIPOS, true) || $evento->empresaId === null) {
            return;
        }
        $uuid = $evento->carga['credito_uuid'] ?? null;
        if (! is_string($uuid) || $uuid === '') {
            return;
        }
        ProcesadorIdempotente::unaVez('cobranza.cumplimiento_por_pago', $evento->uuid, function () use ($evento, $uuid): void {
            $creditoId = DB::table('creditos')->where('empresa_id', $evento->empresaId)->where('uuid', $uuid)->value('id');
            if ($creditoId !== null) {
                $this->evaluador->evaluarCredito((int) $creditoId);
            }
        });
    }
}
