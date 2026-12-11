<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Datos;

/** Corte cerrado resuelto para leer sus snapshots (id interno + fecha de partición). */
final readonly class CorteResuelto
{
    public function __construct(public int $id, public string $fecha_corte, public string $tipo) {}
}
