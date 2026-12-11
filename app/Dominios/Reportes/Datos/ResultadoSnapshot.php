<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Datos;

/** Resultado de un ProveedorSnapshotCorte: filas generadas y sumas de control (cadenas decimales). */
final readonly class ResultadoSnapshot
{
    /**
     * @param  array<string, string>  $sumasControl
     */
    public function __construct(public int $filas, public array $sumasControl = []) {}
}
