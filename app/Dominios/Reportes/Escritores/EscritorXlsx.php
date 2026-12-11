<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Escritores;

use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Enums\TipoColumna;
use DateTimeImmutable;
use DateTimeZone;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderStyle;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;

/**
 * XLSX por streaming con OpenSpout (cadenas en línea: memoria constante sin tabla de cadenas
 * compartidas). Celdas tipadas: montos/decimales/enteros numéricos (sin float en el cálculo, ver
 * FormatoValores::numeroExcel), fechas como fecha Excel con formato dd/mm/yyyy, textos como cadena
 * (nunca fórmula) con protección contra inyección.
 *
 * Layout fijo (Lendus): filas de título tal cual, encabezados en la fila siguiente, solo la hoja de
 * datos (los importadores leen la hoja 0). Diseño CoreLana: banda de marca, título, filtros, encabezado
 * con color de marca, fila congelada, autofiltro, anchos por tipo, filas de grupo/subtotal/total con
 * estilo y una hoja «Filtros».
 */
final class EscritorXlsx implements EscritorReporte
{
    private ?Writer $writer = null;

    private MetadatosEscritura $meta;

    /** @var list<Columna> */
    private array $columnas = [];

    /** @var array<string, Style> */
    private array $estilos = [];

    private int $filaEncabezado = 0;

    private int $filasEscritas = 0;

    private string $ruta = '';

    public function abrir(string $rutaLocal, MetadatosEscritura $meta): void
    {
        $this->meta = $meta;
        $this->ruta = $rutaLocal;
        $this->columnas = $meta->diseno->columnas;
        $this->crearEstilos($meta->colorMarca);

        $this->writer = new Writer(new Options(
            DEFAULT_COLUMN_WIDTH: 14.0,
            properties: new Properties(title: $meta->nombreReporte, application: 'CoreLana', creator: 'CoreLana', lastModifiedBy: 'CoreLana'),
        ));
        $this->writer->openToFile($rutaLocal);
        $hoja = $this->writer->getCurrentSheet();
        $hoja->setName(self::nombreHoja($meta->nombreHoja));

        if ($meta->diseno->layoutFijo) {
            foreach ($meta->filasTitulo ?? [] as $fila) {
                $this->agregar(new Row(array_map(fn (?string $v) => $v === null ? new EmptyCell(null) : new StringCell(FormatoValores::seguro($v)), $fila)));
            }
            $this->agregar(new Row(array_map(fn (Columna $c) => new StringCell($c->encabezado, $this->estilos['encabezado_fijo']), $this->columnas)));
            $this->filaEncabezado = $this->filasEscritas;

            return;
        }

        $this->agregar(new Row([new StringCell($meta->empresaNombre, $this->estilos['marca'])]));
        $this->agregar(new Row([new StringCell((string) ($meta->diseno->titulo ?? $meta->nombreReporte), $this->estilos['titulo'])]));
        $sub = array_filter([$meta->diseno->subtitulo, $this->resumenFiltros(), 'Generado: '.$meta->generadoEn->format('d/m/Y H:i')]);
        $this->agregar(new Row([new StringCell(FormatoValores::seguro(implode(' · ', $sub)), $this->estilos['subtitulo'])]));
        $this->agregar(new Row([new EmptyCell(null)]));
        $this->agregar(new Row(array_map(fn (Columna $c) => new StringCell($c->encabezado, $this->estilos['encabezado']), $this->columnas)));
        $this->filaEncabezado = $this->filasEscritas;

        $hoja->setSheetView(new SheetView(freezeRow: max(1, $this->filaEncabezado + 1)));
        foreach ($this->columnas as $i => $c) {
            $hoja->setColumnWidth($c->ancho ?? self::ancho($c), $i + 1);
        }
    }

    public function escribir(array $evento): void
    {
        $tipo = $evento['tipo'];
        if ($tipo === 'fila') {
            /** @var array<string, mixed> $valores */
            $valores = $evento['valores'];
            $this->agregar(new Row(array_map(fn (Columna $c) => $this->celda($valores[$c->clave] ?? null, $c, null), $this->columnas)));

            return;
        }
        if ($this->meta->diseno->layoutFijo) {
            return; // Lendus: sin filas de grupo ni totales (el consumidor espera solo datos).
        }
        if ($tipo === 'grupo') {
            $this->agregar(new Row([new StringCell(FormatoValores::seguro((string) $evento['etiqueta']), $this->estilos['grupo'])]));

            return;
        }
        /** @var array<string, string> $valores */
        $valores = $evento['valores'];
        $estilo = $tipo === 'total' ? 'total' : 'subtotal';
        $celdas = [];
        foreach ($this->columnas as $i => $c) {
            $celdas[] = match (true) {
                $c->totalizable && isset($valores[$c->clave]) => $this->celda($valores[$c->clave], $c, $estilo),
                $i === 0 => new StringCell(FormatoValores::seguro((string) $evento['etiqueta']).' ('.$evento['conteo'].')', $this->estilos[$estilo.'_texto']),
                default => new StringCell('', $this->estilos[$estilo.'_texto']),
            };
        }
        $this->agregar(new Row($celdas));
    }

    public function cerrar(): void
    {
        if ($this->writer === null) {
            return;
        }
        if (! $this->meta->diseno->layoutFijo) {
            $encabezado = max(1, $this->filaEncabezado);
            $ultima = max($encabezado, $this->filasEscritas);
            $this->writer->getCurrentSheet()->setAutoFilter(new AutoFilter(0, $encabezado, max(0, count($this->columnas) - 1), $ultima));
            $this->hojaFiltros();
        }
        $this->writer->close();
        $this->writer = null;
    }

    public function abortar(): void
    {
        try {
            $this->writer?->close();
        } catch (\Throwable) {
            // El archivo parcial se descarta.
        }
        $this->writer = null;
        if ($this->ruta !== '' && is_file($this->ruta)) {
            @unlink($this->ruta);
        }
    }

    private function hojaFiltros(): void
    {
        if ($this->writer === null) {
            return;
        }
        $hoja = $this->writer->addNewSheetAndMakeItCurrent();
        $hoja->setName('Filtros');
        $hoja->setColumnWidth(28, 1);
        $hoja->setColumnWidth(70, 2);
        $this->writer->addRow(new Row([new StringCell('Parámetros del reporte', $this->estilos['titulo'])]));
        $filas = array_merge([
            ['Reporte', $this->meta->nombreReporte],
            ['Empresa', $this->meta->empresaRazonSocial],
            ['Generado por', $this->meta->generadoPor],
            ['Generado en', $this->meta->generadoEn->format('d/m/Y H:i:s')],
            ['Agrupación', implode(' → ', array_map(fn (string $g) => $this->meta->diseno->etiquetasGrupo[$g] ?? $g, $this->meta->diseno->agrupar)) ?: 'Ninguna'],
        ], $this->meta->filtros);
        foreach ($filas as [$etiqueta, $valor]) {
            $this->writer->addRow(new Row([new StringCell($etiqueta, $this->estilos['encabezado']), new StringCell(FormatoValores::seguro($valor))]));
        }
    }

    private function celda(mixed $valor, Columna $c, ?string $estilo): Cell
    {
        $s = $this->estilos[($estilo !== null ? $estilo.'_' : '').$c->tipo->value] ?? $this->estilos[$estilo !== null ? $estilo.'_texto' : 'texto'];
        if ($valor === null || $valor === '') {
            return $estilo === null ? new EmptyCell(null) : new StringCell('', $s);
        }
        if (is_bool($valor)) {
            return new StringCell($valor ? 'SI' : 'NO', $s);
        }

        if ($c->tipo->esNumerico()) {
            $numero = FormatoValores::numeroExcel($valor, $c->tipo);

            return $numero !== null ? new NumericCell($numero, $s) : new StringCell(FormatoValores::seguro(is_scalar($valor) ? (string) $valor : ''), $s);
        }
        if ($c->tipo === TipoColumna::Fecha && is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($valor, 0, 10)) === 1) {
            $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', substr($valor, 0, 10), new DateTimeZone('UTC'));
            if ($fecha !== false) {
                return new DateTimeCell($fecha, $s);
            }
        }

        return new StringCell(FormatoValores::seguro(is_scalar($valor) ? (string) $valor : ''), $s);
    }

    private function agregar(Row $fila): void
    {
        $this->writer?->addRow($fila);
        $this->filasEscritas++;
    }

    private function resumenFiltros(): string
    {
        return implode(' · ', array_map(fn (array $f) => $f[0].': '.$f[1], $this->meta->filtros));
    }

    private function crearEstilos(string $color): void
    {
        $color = strtoupper(ltrim($color, '#'));
        if (preg_match('/^[0-9A-F]{6}$/', $color) !== 1) {
            $color = '0F766E';
        }
        $formatos = [
            TipoColumna::Monto->value => '#,##0.00', TipoColumna::Decimal->value => '0.00########',
            TipoColumna::Porcentaje->value => '0.00%', TipoColumna::Entero->value => '0', TipoColumna::Fecha->value => 'dd/mm/yyyy',
        ];
        $borde = new Border(new BorderPart(BorderName::TOP, Color::BLACK, BorderWidth::THIN, BorderStyle::SOLID));
        $base = ['texto' => new Style];
        foreach ($formatos as $tipo => $f) {
            $base[$tipo] = new Style(format: $f);
        }
        foreach ($base as $tipo => $estilo) {
            $this->estilos[$tipo] = $estilo;
            $this->estilos['subtotal_'.$tipo] = $estilo->withFontBold(true)->withBackgroundColor('E2E8F0');
            $this->estilos['total_'.$tipo] = new Style(fontBold: true, fontColor: Color::WHITE, backgroundColor: $color, border: $borde, format: $formatos[$tipo] ?? null);
        }
        $this->estilos['marca'] = new Style(fontBold: true, fontSize: 14, fontColor: $color);
        $this->estilos['titulo'] = new Style(fontBold: true, fontSize: 12);
        $this->estilos['subtitulo'] = new Style(fontItalic: true, fontSize: 9, fontColor: '475569');
        $this->estilos['encabezado'] = new Style(fontBold: true, fontColor: Color::WHITE, backgroundColor: $color, shouldWrapText: true);
        $this->estilos['encabezado_fijo'] = new Style(fontBold: true);
        $this->estilos['grupo'] = new Style(fontBold: true, fontColor: $color, backgroundColor: 'F1F5F9');
    }

    private static function ancho(Columna $c): float
    {
        return match ($c->tipo) {
            TipoColumna::Monto => 15.0,
            TipoColumna::Fecha => 12.0,
            TipoColumna::Entero, TipoColumna::SiNo => 9.0,
            TipoColumna::Codigo => 16.0,
            default => (float) min(40, max(12, mb_strlen($c->encabezado) + 4)),
        };
    }

    /** Nombre de hoja válido en Excel (≤ 31 caracteres, sin : \ / ? * [ ]). */
    private static function nombreHoja(string $nombre): string
    {
        return mb_substr(str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $nombre), 0, 31) ?: 'Reporte';
    }
}
