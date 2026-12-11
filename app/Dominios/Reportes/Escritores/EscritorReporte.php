<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Escritores;

/**
 * Escritor de un formato de salida. Recibe los eventos de ProcesadorFilas en streaming y escribe a un
 * archivo local temporal; el motor lo sube después al disco de reportes.
 */
interface EscritorReporte
{
    public function abrir(string $rutaLocal, MetadatosEscritura $meta): void;

    /**
     * @param  array<string, mixed>  $evento
     */
    public function escribir(array $evento): void;

    public function cerrar(): void;

    /** Libera recursos si el reporte se aborta (cancelado o fallido). */
    public function abortar(): void;
}
