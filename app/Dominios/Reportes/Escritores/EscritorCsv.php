<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Escritores;

use App\Dominios\Reportes\Datos\Columna;
use RuntimeException;

/**
 * CSV UTF-8 con BOM (Excel en español lo abre con acentos), separador coma. Montos en decimal plano
 * (1234.56) para que sea legible por máquina; fechas ISO. Textos protegidos contra inyección de
 * fórmulas. Layouts fijos: solo encabezados + datos (sin filas de título ni totales).
 */
final class EscritorCsv implements EscritorReporte
{
    /** @var resource|null */
    private $archivo = null;

    private MetadatosEscritura $meta;

    private string $ruta = '';

    public function abrir(string $rutaLocal, MetadatosEscritura $meta): void
    {
        $this->meta = $meta;
        $this->ruta = $rutaLocal;
        $archivo = fopen($rutaLocal, 'wb');
        if ($archivo === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal del reporte.');
        }
        $this->archivo = $archivo;
        fwrite($archivo, "\xEF\xBB\xBF");
        $this->linea(array_map(fn (Columna $c) => FormatoValores::seguro($c->encabezado), $meta->diseno->columnas));
    }

    public function escribir(array $evento): void
    {
        $tipo = $evento['tipo'];
        if ($tipo === 'fila') {
            /** @var array<string, mixed> $valores */
            $valores = $evento['valores'];
            $this->linea(array_map(fn (Columna $c) => FormatoValores::texto($valores[$c->clave] ?? null, $c->tipo, false), $this->meta->diseno->columnas));

            return;
        }
        if ($this->meta->diseno->layoutFijo || $tipo === 'grupo') {
            return;
        }
        /** @var array<string, string> $valores */
        $valores = $evento['valores'];
        $linea = [];
        foreach ($this->meta->diseno->columnas as $i => $c) {
            $linea[] = match (true) {
                $c->totalizable && isset($valores[$c->clave]) => $valores[$c->clave],
                $i === 0 => FormatoValores::seguro((string) $evento['etiqueta']),
                default => '',
            };
        }
        $this->linea($linea);
    }

    public function cerrar(): void
    {
        if ($this->archivo !== null) {
            fclose($this->archivo);
            $this->archivo = null;
        }
    }

    public function abortar(): void
    {
        $this->cerrar();
        if ($this->ruta !== '' && is_file($this->ruta)) {
            @unlink($this->ruta);
        }
    }

    /**
     * @param  list<string>  $valores
     */
    private function linea(array $valores): void
    {
        if ($this->archivo !== null) {
            fputcsv($this->archivo, $valores, ',', '"', '');
        }
    }
}
