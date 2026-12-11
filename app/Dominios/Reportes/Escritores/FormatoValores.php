<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Escritores;

use App\Dominios\Reportes\Enums\TipoColumna;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\RoundingMode;

/**
 * Conversión de valores (cadenas decimales, fechas Y-m-d) a texto o número sin pasar por float en el
 * cálculo. Anti-inyección de fórmulas: todo texto que empiece con = + - @ TAB o CR se antepone con '.
 */
final class FormatoValores
{
    /** Dígitos significativos que un double representa exactamente al escribirse en XLSX. */
    public const DIGITOS_SEGUROS = 15;

    public static function seguro(string $texto): string
    {
        return preg_match('/^[=+\-@\t\r]/', $texto) === 1 ? "'".$texto : $texto;
    }

    public static function esDecimal(mixed $valor): bool
    {
        return is_int($valor) || (is_string($valor) && preg_match('/^-?\d+(\.\d+)?$/', $valor) === 1);
    }

    /**
     * Número para celda XLSX: int si es entero; float solo si la cadena tiene ≤ 15 dígitos
     * significativos (el double reproduce exactamente el decimal al serializarse); si no, null y el
     * escritor lo deja como texto (documentado en docs/reportes.md §5).
     */
    public static function numeroExcel(mixed $valor, TipoColumna $tipo): int|float|null
    {
        if (! self::esDecimal($valor)) {
            return null;
        }
        $texto = (string) $valor;
        if ($tipo === TipoColumna::Entero || ! str_contains($texto, '.')) {
            return strlen(ltrim($texto, '-')) <= 18 ? (int) $texto : null;
        }
        $digitos = strlen(ltrim(str_replace(['-', '.'], '', $texto), '0'));
        if ($digitos > self::DIGITOS_SEGUROS) {
            return null;
        }
        $numero = (float) $texto;

        return Decimal::de((string) $numero)->isEqualTo(Decimal::de($texto)) ? $numero : null;
    }

    /** Texto legible para PDF/CSV. $legible = separador de miles (PDF). */
    public static function texto(mixed $valor, TipoColumna $tipo, bool $legible): string
    {
        if ($valor === null || $valor === '') {
            return '';
        }
        if (is_bool($valor)) {
            return $valor ? 'SI' : 'NO';
        }
        $texto = is_scalar($valor) ? (string) $valor : '';

        return match ($tipo) {
            TipoColumna::Monto => self::esDecimal($texto) ? ($legible ? self::miles(Decimal::texto($texto)) : Decimal::texto($texto)) : self::seguro($texto),
            TipoColumna::Porcentaje => self::esDecimal($texto) ? Decimal::de($texto)->multipliedBy(100)->toScale(2, RoundingMode::HalfUp).' %' : self::seguro($texto),
            TipoColumna::Fecha => self::fecha($texto, $legible),
            TipoColumna::Entero, TipoColumna::Decimal => self::esDecimal($texto) ? $texto : self::seguro($texto),
            default => self::seguro($texto),
        };
    }

    public static function miles(string $decimal): string
    {
        $negativo = str_starts_with($decimal, '-');
        [$entero, $fraccion] = array_pad(explode('.', ltrim($decimal, '-'), 2), 2, null);
        $entero = strrev(implode(',', str_split(strrev($entero), 3)));

        return ($negativo ? '-' : '').$entero.($fraccion !== null ? '.'.$fraccion : '');
    }

    private static function fecha(string $texto, bool $legible): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', substr($texto, 0, 10), $m) === 1) {
            return $legible ? "{$m[3]}/{$m[2]}/{$m[1]}" : substr($texto, 0, 10);
        }

        return self::seguro($texto);
    }
}
