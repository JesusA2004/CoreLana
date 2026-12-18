<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Escuchas;

use App\Dominios\Revisiones\Servicios\IndiceCasosRevision;
use App\Dominios\Revisiones\Servicios\RegistroFuentesRevision;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * Alimenta casos_revision con los eventos outbox de los dominios dueños (p. ej. pagos.pago_en_revision,
 * sincronizacion.operacion_en_revision, caja.diferencia_registrada). Por cada fuente que declare el evento,
 * vuelve a leer el origen (no confía en la carga) y crea, actualiza o cierra el caso. Una vez por evento y
 * fuente; la conciliación periódica corrige cualquier evento perdido.
 */
final class IndexarCasosDesdeOutbox
{
    public function __construct(
        private readonly RegistroFuentesRevision $fuentes,
        private readonly IndiceCasosRevision $indice,
    ) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->empresaId === null || str_starts_with($evento->tipo, 'revisiones.')) {
            return;
        }
        foreach ($this->fuentes->todas() as $tipo => $fuente) {
            if (! in_array($evento->tipo, $fuente->eventos(), true)) {
                continue;
            }
            $uuid = $fuente->fuenteDesdeEvento($evento);
            if ($uuid === null || $uuid === '') {
                continue;
            }
            ProcesadorIdempotente::unaVez('revisiones.indexar:'.$tipo, $evento->uuid, function () use ($fuente, $uuid): void {
                $this->indice->sincronizar($fuente, $uuid);
            });
        }
    }
}
