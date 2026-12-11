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
    }

    public function handle(ContextoEmpresa $contexto): void
    {
        if ($this->evento->idCorrelacion !== null) {
            Context::add('id_correlacion', $this->evento->idCorrelacion);
        }

        $entregar = fn () => Event::dispatch($this->evento->tipo, [$this->evento]);

        if ($this->evento->empresaId !== null) {
            $contexto->ejecutarEn($this->evento->empresaId, $entregar);

            return;
        }

        $entregar();
    }
}
