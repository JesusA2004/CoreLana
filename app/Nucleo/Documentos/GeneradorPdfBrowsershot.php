<?php

namespace App\Nucleo\Documentos;

use Illuminate\Contracts\View\Factory as FabricaVistas;
use Spatie\Browsershot\Browsershot;
use Throwable;

/**
 * PDF con Chrome headless (spatie/browsershot + puppeteer de node_modules).
 *
 * Configuración (config/documentos.php): BROWSERSHOT_NODE_BINARY, BROWSERSHOT_NPM_BINARY,
 * BROWSERSHOT_CHROME_PATH, BROWSERSHOT_TIMEOUT, BROWSERSHOT_SIN_SANDBOX.
 * El HTML se entrega en línea (sin URL ni archivos locales): las vistas no deben depender
 * de recursos externos (sin CDN); estilos e imágenes en línea.
 */
final class GeneradorPdfBrowsershot implements GeneradorPdf
{
    public function __construct(private readonly FabricaVistas $vistas) {}

    public function renderizar(string $vista, array $datos, OpcionesPdf $opciones): string
    {
        if (! $this->vistas->exists($vista)) {
            throw new ErrorGeneracionPdf("La vista de PDF [{$vista}] no existe.");
        }

        $html = $this->vistas->make($vista, $datos)->render();

        try {
            return $this->configurar(Browsershot::html($html), $opciones)->pdf();
        } catch (Throwable $e) {
            throw new ErrorGeneracionPdf('No fue posible generar el PDF: '.mb_substr($e->getMessage(), 0, 500), previous: $e);
        }
    }

    public function configurar(Browsershot $b, OpcionesPdf $opciones): Browsershot
    {
        $config = (array) config('documentos.browsershot', []);

        if (! empty($config['node'])) {
            $b->setNodeBinary((string) $config['node']);
        }
        if (! empty($config['npm'])) {
            $b->setNpmBinary((string) $config['npm']);
        }
        if (! empty($config['chrome'])) {
            $b->setChromePath((string) $config['chrome']);
        }
        if (is_dir(base_path('node_modules'))) {
            $b->setNodeModulePath(base_path('node_modules'));
        }
        if (! empty($config['sin_sandbox'])) {
            $b->noSandbox();
        }

        $b->format($opciones->formato)
            ->landscape($opciones->horizontal)
            ->margins($opciones->margenSuperior, $opciones->margenDerecho, $opciones->margenInferior, $opciones->margenIzquierdo)
            ->timeout($opciones->timeoutSegundos ?? (int) ($config['timeout'] ?? 60));

        if ($opciones->imprimirFondo) {
            $b->showBackground();
        }

        $pie = $opciones->pieEfectivo();
        if ($pie !== null || $opciones->encabezadoHtml !== null) {
            $b->showBrowserHeaderAndFooter()
                ->headerHtml($opciones->encabezadoHtml ?? '<span></span>')
                ->footerHtml($pie ?? '<span></span>');
        }

        return $b;
    }
}
