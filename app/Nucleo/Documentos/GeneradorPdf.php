<?php

namespace App\Nucleo\Documentos;

use Illuminate\Container\Attributes\Bind;

/**
 * Contrato de generación de PDF a partir de una vista Blade.
 *
 * Implementación por defecto: GeneradorPdfBrowsershot (Chrome headless vía puppeteer).
 * Pruebas: app()->instance(GeneradorPdf::class, new GeneradorPdfFalso).
 *
 * Las vistas extienden el layout compartido resources/views/pdf/layouts/documento.blade.php
 * y reciben los datos ya formateados (montos como cadena); la vista no calcula.
 */
#[Bind(GeneradorPdfBrowsershot::class)]
interface GeneradorPdf
{
    /**
     * @param  array<string, mixed>  $datos
     * @return string Bytes del PDF
     *
     * @throws ErrorGeneracionPdf
     */
    public function renderizar(string $vista, array $datos, OpcionesPdf $opciones): string;
}
