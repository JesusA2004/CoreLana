<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Trabajos;

use App\Dominios\Rutas\Servicios\EvaluadorRastreo;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Evaluación asíncrona (cola `geolocalizacion`) de los puntos pendientes de una jornada, para lotes
 * grandes de sincronización. Idempotente: solo toma puntos con evaluado_en IS NULL y bloquea la jornada.
 */
final class EvaluarPuntosJornada implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public readonly int $empresaId, public readonly int $jornadaId)
    {
        $this->onQueue('geolocalizacion');
        $this->afterCommit();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(EvaluadorRastreo $evaluador): void
    {
        $evaluador->evaluarPendientes($this->jornadaId);
    }
}
