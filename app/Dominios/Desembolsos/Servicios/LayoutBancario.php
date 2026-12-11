<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Nucleo\Dinero\Decimal;

/**
 * Layout genérico de dispersión SPEI para carga manual en la banca electrónica y lectura de su archivo de
 * confirmación. Formatos:
 *   csv: separado por comas con encabezado (RFC 4180, comillas dobles).
 *   txt: separado por «|» sin encabezado (layouts de banca electrónica tipo «pipe»).
 *
 * Envío:        referencia, clabe_beneficiario, nombre_beneficiario, monto, concepto, referencia_numerica
 * Confirmación: referencia, estado (exitoso|liquidada|rechazado|devuelta), clave_rastreo, fecha (aaaa-mm-dd), motivo
 *
 * Montos con 2 decimales y punto; nunca float. Los layouts propietarios por banco se agregan como formatos.
 */
final class LayoutBancario
{
    public const FORMATOS = ['csv', 'txt'];

    public const COLUMNAS_ENVIO = ['referencia', 'clabe_beneficiario', 'nombre_beneficiario', 'monto', 'concepto', 'referencia_numerica'];

    /**
     * @param  list<array{referencia: string, clabe_beneficiario: string, nombre_beneficiario: string, monto: string, concepto: string, referencia_numerica: string}>  $filas
     */
    public function generar(array $filas, string $formato = 'csv'): string
    {
        $this->exigirFormato($formato);
        $lineas = [];
        if ($formato === 'csv') {
            $lineas[] = implode(',', self::COLUMNAS_ENVIO);
        }
        foreach ($filas as $f) {
            $valores = [];
            foreach (self::COLUMNAS_ENVIO as $c) {
                $v = $c === 'nombre_beneficiario' || $c === 'concepto' ? self::limpiar($f[$c], $c === 'concepto' ? 40 : 40) : $f[$c];
                $valores[] = $formato === 'csv' ? self::csv($v) : str_replace('|', ' ', $v);
            }
            $lineas[] = implode($formato === 'csv' ? ',' : '|', $valores);
        }

        return implode("\r\n", $lineas)."\r\n";
    }

    /**
     * @return list<array{linea: int, referencia: string, estado: string, clave_rastreo: string|null, fecha: string|null, motivo: string|null}>
     */
    public function leerConfirmacion(string $contenido): array
    {
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido) ?? $contenido;
        $resultado = [];
        $numero = 0;
        foreach (preg_split('/\r\n|\n|\r/', $contenido) ?: [] as $linea) {
            $numero++;
            if (trim($linea) === '') {
                continue;
            }
            $campos = str_contains($linea, '|') ? explode('|', $linea) : str_getcsv($linea, ',', '"', '');
            $campos = array_map(fn ($v) => trim((string) $v), $campos);
            if ($numero === 1 && strtolower($campos[0]) === 'referencia') {
                continue;
            }
            $estado = strtolower($campos[1] ?? '');
            $estado = match ($estado) {
                'exitoso', 'liquidada', 'liquidado', 'aplicada' => 'exitoso',
                'rechazado', 'rechazada', 'devuelta', 'devuelto' => 'rechazado',
                default => throw new ErrorDesembolso('confirmacion_invalida', "Línea {$numero}: estado «{$estado}» no reconocido."),
            };
            $fecha = ($campos[3] ?? '') !== '' ? $campos[3] : null;
            if ($fecha !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
                throw new ErrorDesembolso('confirmacion_invalida', "Línea {$numero}: fecha inválida.");
            }
            $resultado[] = [
                'linea' => $numero,
                'referencia' => $campos[0],
                'estado' => $estado,
                'clave_rastreo' => ($campos[2] ?? '') !== '' ? mb_substr($campos[2], 0, 40) : null,
                'fecha' => $fecha,
                'motivo' => ($campos[4] ?? '') !== '' ? mb_substr($campos[4], 0, 300) : null,
            ];
        }

        return $resultado;
    }

    public static function monto(string $monto): string
    {
        return Decimal::texto(Decimal::monto($monto));
    }

    /** Mayúsculas sin acentos ni caracteres fuera del juego SPEI. */
    public static function limpiar(string $texto, int $largo): string
    {
        $t = strtr(mb_strtoupper($texto), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
        $t = preg_replace('/[^A-Z0-9 .,\-]/', '', $t) ?? '';

        return mb_substr(trim(preg_replace('/\s+/', ' ', $t) ?? ''), 0, $largo);
    }

    private static function csv(string $v): string
    {
        return preg_match('/[",\r\n]/', $v) ? '"'.str_replace('"', '""', $v).'"' : $v;
    }

    private function exigirFormato(string $formato): void
    {
        if (! in_array($formato, self::FORMATOS, true)) {
            throw new ErrorDesembolso('formato_invalido', 'Formato de layout no soportado (csv | txt).');
        }
    }
}
