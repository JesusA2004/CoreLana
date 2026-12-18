<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Servicios;

use App\Dominios\Migracion\Excepciones\ErrorMigracion;
use DateTimeInterface;
use Generator;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;
use Throwable;

/**
 * Lector en streaming (CSV o XLSX, primera hoja) de los archivos de migración. Busca la fila de
 * encabezados en las primeras 15 filas (los reportes de Lendus traen 3-4 filas de título) por los
 * alias de la plantilla (Plantillas::columnas) y entrega cada fila como campo => TEXTO. Los números
 * de XLSX se convierten a su decimal exacto más corto: nunca se opera con float.
 */
final class LectorArchivoMigracion
{
    public const FILAS_BUSQUEDA_ENCABEZADO = 15;

    /**
     * @return Generator<int, array<string, string|null>> número de fila de datos (1..n) => campos
     */
    public function leer(string $ruta, string $formato, string $tipoRegistro): Generator
    {
        $columnas = Plantillas::columnas($tipoRegistro);
        $filas = $formato === 'xlsx' ? $this->xlsx($ruta) : $this->csv($ruta);
        $indices = null;
        $buscadas = 0;
        $n = 0;
        foreach ($filas as $celdas) {
            if ($indices === null) {
                $indices = $this->encabezado($celdas, $columnas);
                if ($indices === null && ++$buscadas >= self::FILAS_BUSQUEDA_ENCABEZADO) {
                    break;
                }

                continue;
            }
            if ($this->vacia($celdas)) {
                continue;
            }
            $n++;
            $fila = [];
            foreach ($indices as $campo => $i) {
                $fila[$campo] = $this->texto($celdas[$i] ?? null);
            }

            yield $n => $fila;
        }
        if ($indices === null) {
            $requeridas = [];
            foreach ($columnas as $campo => [$alias, $obligatoria]) {
                if ($obligatoria) {
                    $requeridas[] = $alias[0];
                }
            }
            throw new ErrorMigracion('encabezado_invalido', 'No se encontró la fila de encabezados con las columnas obligatorias de la plantilla.', ['requeridas' => $requeridas]);
        }
    }

    /**
     * @param  list<mixed>  $celdas
     * @param  array<string, array{0: list<string>, 1: bool, 2: bool}>  $columnas
     * @return array<string, int>|null campo => índice
     */
    private function encabezado(array $celdas, array $columnas): ?array
    {
        $posiciones = [];
        foreach ($celdas as $i => $c) {
            $nombre = Plantillas::normalizarEncabezado((string) $this->texto($c));
            if ($nombre !== '' && ! isset($posiciones[$nombre])) {
                $posiciones[$nombre] = (int) $i; // la primera coincidencia gana (como Reportes)
            }
        }
        $indices = [];
        $usadas = [];
        foreach ($columnas as $campo => [$alias, $obligatoria]) {
            foreach ($alias as $a) {
                if (isset($posiciones[$a]) && ! isset($usadas[$posiciones[$a]])) {
                    $indices[$campo] = $posiciones[$a];
                    $usadas[$posiciones[$a]] = true;
                    break;
                }
            }
            if ($obligatoria && ! isset($indices[$campo])) {
                return null;
            }
        }

        return $indices;
    }

    private function texto(mixed $c): ?string
    {
        $t = match (true) {
            $c === null => null,
            $c instanceof DateTimeInterface => $c->format('Y-m-d'),
            is_float($c) => self::decimalDeFloat($c),
            is_bool($c) => $c ? 'SI' : 'NO',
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
            throw new ErrorMigracion('archivo_ilegible', 'No se pudo abrir el archivo CSV.');
        }
        try {
            $primera = (string) fgets($archivo);
            $delimitador = substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';
            rewind($archivo);
            while (($celdas = fgetcsv($archivo, null, $delimitador, '"', '')) !== false) {
                yield array_map(fn ($v) => $v === null ? null : (mb_check_encoding((string) $v, 'UTF-8') ? $v : mb_convert_encoding((string) $v, 'UTF-8', 'Windows-1252')), $celdas);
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
            throw new ErrorMigracion('archivo_ilegible', 'No se pudo abrir el archivo XLSX.');
        }
        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $fila) {
                    yield array_values($fila->toArray());
                }
                break;
            }
        } finally {
            $lector->close();
        }
    }
}
