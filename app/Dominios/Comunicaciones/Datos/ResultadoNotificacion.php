<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Datos;

use App\Dominios\Comunicaciones\Modelos\Notificacion;

final readonly class ResultadoNotificacion
{
    /**
     * @param  array<string, string>  $estadosPorCanal  canal => estado del envío
     */
    public function __construct(
        public Notificacion $notificacion,
        public bool $duplicada,
        public array $estadosPorCanal,
    ) {}
}
