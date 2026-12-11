<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Escritores;

use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Nucleo\Documentos\GeneradorPdf;
use App\Nucleo\Documentos\OpcionesPdf;
use RuntimeException;

/**
 * PDF con Browsershot (GeneradorPdf del Núcleo) y la vista pdf.reportes.tabla. Las filas se acumulan
 * ya formateadas (texto) en bloques de BLOQUE filas (tbody por bloque: Chrome pagina sin recalcular
 * una tabla gigante) hasta el límite configurable `corelana.reportes.limite_filas_pdf` (5,000 por
 * omisión); al excederlo falla con un mensaje claro para usar Excel. Encabezado de marca (logo opcional
 * de la empresa), título/subtítulo, resumen de filtros, fecha de generación y pie «Página X de Y».
 */
final class EscritorPdf implements EscritorReporte
{
    public const BLOQUE = 500;

    private MetadatosEscritura $meta;

    private string $ruta = '';

    /** @var list<list<array<string, mixed>>> */
    private array $bloques = [];

    /** @var list<array<string, mixed>> */
    private array $actual = [];

    private int $filas = 0;

    public function __construct(private readonly GeneradorPdf $generador) {}

    public function abrir(string $rutaLocal, MetadatosEscritura $meta): void
    {
        $this->meta = $meta;
        $this->ruta = $rutaLocal;
    }

    public function escribir(array $evento): void
    {
        $tipo = (string) $evento['tipo'];
        if ($tipo === 'fila') {
            if (++$this->filas > $this->meta->limitePdf) {
                throw new ErrorReportes('pdf_excede_limite', "El PDF admite hasta {$this->meta->limitePdf} filas. Para reportes más grandes solicite el formato Excel (xlsx).", ['limite' => $this->meta->limitePdf]);
            }
            /** @var array<string, mixed> $valores */
            $valores = $evento['valores'];
            $this->actual[] = ['tipo' => 'fila', 'celdas' => array_map(fn (Columna $c) => [
                'texto' => FormatoValores::texto($valores[$c->clave] ?? null, $c->tipo, true),
                'num' => $c->tipo->esNumerico(),
            ], $this->meta->diseno->columnas)];
        } elseif ($tipo === 'grupo') {
            $this->actual[] = ['tipo' => 'grupo', 'nivel' => (int) $evento['nivel'], 'etiqueta' => (string) $evento['etiqueta']];
        } else {
            /** @var array<string, string> $valores */
            $valores = $evento['valores'];
            $this->actual[] = [
                'tipo' => $tipo,
                'etiqueta' => (string) $evento['etiqueta'].' ('.$evento['conteo'].')',
                'celdas' => array_map(fn (Columna $c) => [
                    'texto' => $c->totalizable && isset($valores[$c->clave]) ? FormatoValores::texto($valores[$c->clave], $c->tipo, true) : '',
                    'num' => true,
                ], $this->meta->diseno->columnas),
            ];
        }
        if (count($this->actual) >= self::BLOQUE) {
            $this->bloques[] = $this->actual;
            $this->actual = [];
        }
    }

    public function cerrar(): void
    {
        if ($this->actual !== []) {
            $this->bloques[] = $this->actual;
            $this->actual = [];
        }
        $m = $this->meta;
        $bytes = $this->generador->renderizar('pdf.reportes.tabla', [
            'empresa' => ['nombre_comercial' => $m->empresaNombre, 'razon_social' => $m->empresaRazonSocial, 'rfc' => $m->empresaRfc],
            'marca' => ['color' => '#'.ltrim($m->colorMarca, '#'), 'logo' => $m->logoDataUri],
            'reporte' => [
                'titulo' => $m->diseno->titulo ?? $m->nombreReporte,
                'subtitulo' => $m->diseno->subtitulo,
                'generado_en' => $m->generadoEn->format('d/m/Y H:i'),
                'generado_por' => $m->generadoPor,
                'filtros' => $m->filtros,
                'filas' => $this->filas,
            ],
            'columnas' => array_map(fn (Columna $c) => ['encabezado' => $c->encabezado, 'num' => $c->tipo->esNumerico()], $m->diseno->columnas),
            'bloques' => $this->bloques,
        ], new OpcionesPdf(
            formato: $m->diseno->papel === 'A4' ? 'A4' : 'Letter',
            horizontal: $m->diseno->orientacion !== 'vertical',
            margenSuperior: 12, margenDerecho: 10, margenInferior: 16, margenIzquierdo: 10,
            leyendaPie: $m->empresaNombre.' · '.($m->diseno->titulo ?? $m->nombreReporte).' · '.$m->generadoEn->format('d/m/Y H:i'),
        ));
        if (file_put_contents($this->ruta, $bytes) === false) {
            throw new RuntimeException('No se pudo escribir el PDF temporal del reporte.');
        }
        $this->bloques = [];
    }

    public function abortar(): void
    {
        $this->bloques = [];
        $this->actual = [];
        if ($this->ruta !== '' && is_file($this->ruta)) {
            @unlink($this->ruta);
        }
    }
}
