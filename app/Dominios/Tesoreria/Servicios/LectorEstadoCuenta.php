<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Enums\FormatoLayout;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Modelos\LayoutEstadoCuenta;
use Generator;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;

/**
 * Lee un estado de cuenta fila por fila (streaming, memoria constante):
 * CSV con fgetcsv nativo, XLSX con openspout (primera hoja). Omite las filas de encabezado
 * y las filas vacías. Entrega [número de línea en el archivo => celdas].
 */
final class LectorEstadoCuenta
{
    /**
     * @return Generator<int, list<mixed>>
     */
    public function filas(string $ruta, LayoutEstadoCuenta $layout): Generator
    {
        return $layout->formato === FormatoLayout::Xlsx ? $this->xlsx($ruta, $layout) : $this->csv($ruta, $layout);
    }

    /**
     * @return Generator<int, list<mixed>>
     */
    private function csv(string $ruta, LayoutEstadoCuenta $layout): Generator
    {
        $archivo = @fopen($ruta, 'rb');
        if ($archivo === false) {
            throw new ErrorTesoreria('No se pudo leer el archivo del estado de cuenta.', 'tesoreria.archivo_ilegible');
        }

        $codificacion = strtoupper($layout->codificacion);

        try {
            $linea = 0;
            while (($celdas = fgetcsv($archivo, null, $layout->delimitador, '"', '')) !== false) {
                $linea++;
                if ($linea === 1 && isset($celdas[0])) {
                    $celdas[0] = (string) preg_replace('/^\xEF\xBB\xBF/', '', $celdas[0]);
                }
                if ($linea <= $layout->filas_encabezado || $this->vacia($celdas)) {
                    continue;
                }
                $valores = array_map(
                    fn ($c) => $c === null ? null : ($codificacion !== 'UTF-8' ? mb_convert_encoding((string) $c, 'UTF-8', $codificacion) : (string) $c),
                    $celdas,
                );

                yield $linea => $valores;
            }
        } finally {
            fclose($archivo);
        }
    }

    /**
     * @return Generator<int, list<mixed>>
     */
    private function xlsx(string $ruta, LayoutEstadoCuenta $layout): Generator
    {
        $lector = new LectorXlsx;
        try {
            $lector->open($ruta);
        } catch (\Throwable) {
            throw new ErrorTesoreria('No se pudo abrir el archivo XLSX del estado de cuenta.', 'tesoreria.archivo_ilegible');
        }

        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                $linea = 0;
                foreach ($hoja->getRowIterator() as $fila) {
                    $linea++;
                    $celdas = $fila->toArray();
                    if ($linea <= $layout->filas_encabezado || $this->vacia($celdas)) {
                        continue;
                    }

                    yield $linea => array_values($celdas);
                }
                break; // solo la primera hoja
            }
        } finally {
            $lector->close();
        }
    }

    /**
     * @param  array<int|string, mixed>  $celdas
     */
    private function vacia(array $celdas): bool
    {
        foreach ($celdas as $c) {
            if ($c !== null && trim((string) (is_scalar($c) ? $c : 'x')) !== '') {
                return false;
            }
        }

        return true;
    }
}
