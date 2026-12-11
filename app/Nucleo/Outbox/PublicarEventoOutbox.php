<?php

namespace App\Nucleo\Outbox;

use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;

/**
 * Job que entrega un evento outbox a los listeners de la aplicación (cola "eventos").
 */
final class PublicarEventoOutbox implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [5, 15, 60, 300, 900];

    public function __construct(public EventoOutbox $evento)
    {
        $this->onQueue('eventos');

        // El relevo encola DENTRO de su transacción para marcar "publicado" solo si el
        // push a la cola tuvo éxito. Ignora after_commit de la conexión a propósito:
        // si el commit falla tras el push habrá re-entrega, y los consumidores son idempotentes.
        $this->beforeCommit();
    }

    public function handle(ContextoEmpresa $contexto): void
    {
        if ($this->evento->idCorrelacion !== null) {
            Context::add('id_correlacion', $this->evento->idCorrelacion);
        }

        // Contrato de consumo: los escuchas auto-descubiertos declaran handle(EventoOutbox $evento)
        // y filtran por $evento->tipo (p. ej. 'pagos.pago_aplicado'). Se despacha el objeto (no el
        // nombre) para que el auto-descubrimiento de Laravel los registre; además se emite por
        // nombre para quien use Event::listen('<dominio>.<hecho>'). Consumidores idempotentes.
        $entregar = function (): void {
            Event::dispatch($this->evento);
            Event::dispatch($this->evento->tipo, [$this->evento]);
        };

        if ($this->evento->empresaId !== null) {
            $contexto->ejecutarEn($this->evento->empresaId, $entregar);

            return;
        }

        $entregar();
    }
}
