<?php

namespace App\Nucleo\Documentos;

use Illuminate\Contracts\View\Factory as FabricaVistas;

/**
 * Doble de pruebas: no lanza Chrome. Devuelve bytes deterministas que empiezan con %PDF
 * (mismos datos => mismos bytes => mismo hash) y registra cada llamada.
 *
 * Por defecto también renderiza la vista Blade (detecta errores de plantilla en pruebas);
 * desactivar con new GeneradorPdfFalso(renderizarVista: false).
 */
final class GeneradorPdfFalso implements GeneradorPdf
{
    /** @var list<array{vista: string, datos: array<string, mixed>, opciones: OpcionesPdf, html: string|null}> */
    public array $llamadas = [];

    public function __construct(private readonly bool $renderizarVista = true) {}

    public function renderizar(string $vista, array $datos, OpcionesPdf $opciones): string
    {
        $html = null;
        if ($this->renderizarVista) {
            $vistas = app(FabricaVistas::class);
            if (! $vistas->exists($vista)) {
                throw new ErrorGeneracionPdf("La vista de PDF [{$vista}] no existe.");
            }
            $html = $vistas->make($vista, $datos)->render();
        }

        $this->llamadas[] = ['vista' => $vista, 'datos' => $datos, 'opciones' => $opciones, 'html' => $html];

        $huella = hash('sha256', $vista.'|'.json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));

        return "%PDF-1.7\n% CoreLana documento falso\n% vista: {$vista}\n% huella: {$huella}\n%%EOF\n";
    }

    /**
     * @return array{vista: string, datos: array<string, mixed>, opciones: OpcionesPdf, html: string|null}|null
     */
    public function ultimaLlamada(): ?array
    {
        return $this->llamadas === [] ? null : $this->llamadas[array_key_last($this->llamadas)];
    }
}
