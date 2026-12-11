<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Pagos\Excepciones\ErrorPago;
use DateTimeInterface;
use Generator;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;
use Throwable;

/**
 * Lector de archivos de pagos de nómina (CSV o XLSX, primera hoja). La primera fila es el encabezado
 * y debe contener las columnas numero_contrato, monto y fecha (en cualquier orden; opcional
 * referencia). Devuelve celdas como TEXTO: los números de XLSX se convierten a su representación
 * decimal exacta más corta (frontera con la hoja de cálculo; nunca se opera con float).
 */
final class LectorArchivoPagos
{
    public const COLUMNAS = ['numero_contrato', 'monto', 'fecha'];

    public const MAX_FILAS = 20000;

    /**
     * @return Generator<int, array{numero_contrato: string|null, monto: string|null, fecha: string|null, referencia: string|null}>
     */
    public function leer(string $ruta, string $formato): Generator
    {
        $filas = $formato === 'xlsx' ? $this->xlsx($ruta) : $this->csv($ruta);
        $indices = null;
        $n = 0;
        foreach ($filas as $linea => $celdas) {
            if ($indices === null) {
                $indices = $this->encabezado($celdas);

                continue;
            }
            if ($this->vacia($celdas)) {
                continue;
            }
            if (++$n > self::MAX_FILAS) {
                throw new ErrorPago('archivo_muy_grande', 'El archivo excede '.self::MAX_FILAS.' filas; divídalo.');
            }
            $valor = fn (?int $i) => $i === null ? null : $this->texto($celdas[$i] ?? null);

            yield $linea => [
                'numero_contrato' => $valor($indices['numero_contrato']),
                'monto' => $valor($indices['monto']),
                'fecha' => $valor($indices['fecha']),
                'referencia' => $valor($indices['referencia']),
            ];
        }
        if ($indices === null) {
            throw new ErrorPago('archivo_vacio', 'El archivo no tiene encabezado ni filas.');
        }
    }

    /**
     * @param  list<mixed>  $celdas
     * @return array{numero_contrato: int, monto: int, fecha: int, referencia: int|null}
     */
    private function encabezado(array $celdas): array
    {
        $mapa = [];
        foreach ($celdas as $i => $c) {
            $nombre = strtolower(trim(str_replace([' ', '-'], '_', (string) $this->texto($c))));
            $nombre = preg_replace('/^\x{FEFF}/u', '', $nombre) ?? $nombre;
            $mapa[$nombre] = $i;
        }
        $faltan = array_values(array_diff(self::COLUMNAS, array_keys($mapa)));
        if ($faltan !== []) {
            throw new ErrorPago('encabezado_invalido', 'Faltan columnas en el encabezado: '.implode(', ', $faltan).'.', ['requeridas' => self::COLUMNAS]);
        }

        return ['numero_contrato' => $mapa['numero_contrato'], 'monto' => $mapa['monto'], 'fecha' => $mapa['fecha'], 'referencia' => $mapa['referencia'] ?? null];
    }

    private function texto(mixed $c): ?string
    {
        $t = match (true) {
            $c === null => null,
            $c instanceof DateTimeInterface => $c->format('Y-m-d'),
            is_float($c) => self::decimalDeFloat($c),
            is_scalar($c) => trim((string) $c),
            default => null,
        };

        return $t === '' ? null : $t;
    }

    /** Representación decimal más corta que reproduce el valor de la celda (sin notación científica). */
    private static function decimalDeFloat(float $valor): string
    {
        $texto = json_encode($valor, JSON_PRESERVE_ZERO_FRACTION) ?: '0';
        if (stripos($texto, 'e') !== false) {
            $texto = rtrim(rtrim(sprintf('%.12F', $valor), '0'), '.');
        }

        return $texto;
    }

    /** @param list<mixed> $celdas */
    private function vacia(array $celdas): bool
    {
        foreach ($celdas as $c) {
            if ($this->texto($c) !== null) {
                return false;
            }
        }

        return true;
    }

    /** @return Generator<int, list<mixed>> */
    private function csv(string $ruta): Generator
    {
        $archivo = @fopen($ruta, 'rb');
        if ($archivo === false) {
            throw new ErrorPago('archivo_ilegible', 'No se pudo abrir el archivo CSV.');
        }
        try {
            $primera = (string) fgets($archivo);
            $delimitador = substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';
            rewind($archivo);
            $linea = 0;
            while (($celdas = fgetcsv($archivo, null, $delimitador, '"', '')) !== false) {
                $linea++;
                yield $linea => array_map(fn ($v) => $v === null ? null : (mb_check_encoding((string) $v, 'UTF-8') ? $v : mb_convert_encoding((string) $v, 'UTF-8', 'Windows-1252')), $celdas);
            }
        } finally {
            fclose($archivo);
        }
    }

    /** @return Generator<int, list<mixed>> */
    private function xlsx(string $ruta): Generator
    {
        $lector = new LectorXlsx;
        try {
            $lector->open($ruta);
        } catch (Throwable) {
            throw new ErrorPago('archivo_ilegible', 'No se pudo abrir el archivo XLSX.');
        }
        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                $linea = 0;
                foreach ($hoja->getRowIterator() as $fila) {
                    $linea++;
                    yield $linea => array_values($fila->toArray());
                }
                break;
            }
        } finally {
            $lector->close();
        }
    }
}
