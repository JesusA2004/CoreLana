<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Enums\Periodicidad;
use App\Dominios\Comunicaciones\Modelos\ProgramacionRecordatorio;
use Carbon\CarbonImmutable;

/**
 * ¿Le toca correr a una programación? Todo se evalúa en la zona horaria de la empresa.
 *
 * La ocurrencia del día (fecha local + hora) está pendiente desde su hora hasta el fin
 * de la ventana de envío: si el planificador estuvo caído unos minutos, se recupera al
 * volver; fuera de la ventana ya no se envía (no se manda un recordatorio de mañana a
 * medianoche). La unicidad de la corrida la garantiza ejecuciones_recordatorio.
 */
final class PlanificadorRecordatorios
{
    public function ocurrenciaPendiente(ProgramacionRecordatorio $p, CarbonImmutable $ahora, string $zona): ?CarbonImmutable
    {
        if (! $p->activa || $p->pausada_en !== null) {
            return null;
        }

        $local = $ahora->setTimezone($zona);
        $fecha = $local->toDateString();

        if ($fecha < $p->vigente_desde->toDateString() || ($p->vigente_hasta !== null && $fecha > $p->vigente_hasta->toDateString())) {
            return null;
        }

        $tocaHoy = match ($p->periodicidad) {
            Periodicidad::Diaria => true,
            Periodicidad::Semanal => $local->dayOfWeekIso === $p->dia_semana,
            Periodicidad::Mensual => $local->day === min((int) $p->dia_mes, $local->daysInMonth),
        };
        if (! $tocaHoy) {
            return null;
        }

        $ocurrencia = CarbonImmutable::parse($fecha.' '.$p->hora, $zona);
        $finVentana = CarbonImmutable::parse($fecha.' '.$p->ventana_fin, $zona);

        if ($local->lessThan($ocurrencia) || $local->greaterThanOrEqualTo($finVentana)) {
            return null;
        }

        return $ocurrencia->utc();
    }
}
