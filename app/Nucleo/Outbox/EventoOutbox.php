<?php

namespace App\Nucleo\Outbox;

/**
 * Evento ya confirmado en base de datos, entregado a los suscriptores de la aplicación.
 * Se despacha como evento de Laravel; los listeners que hagan trabajo con efectos
 * deben envolverlo en ProcesadorIdempotente::unaVez().
 */
final readonly class EventoOutbox
{
    /**
     * @param  array<string, mixed>  $carga
     */
    public function __construct(
        public string $uuid,
        public ?int $empresaId,
        public string $tipo,
        public string $agregadoTipo,
        public int $agregadoId,
        public array $carga,
        public ?string $idCorrelacion,
    ) {}
}
