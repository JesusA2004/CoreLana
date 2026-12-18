<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Servicios;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Conversión de los valores de texto del archivo a valores canónicos (sin float):
 *  - montos «1,234.50», «$1234.5», «1234» → «1234.50» (máx. 2 decimales; más decimales = inválido);
 *  - tasas como fracción (0.6 = 60 %); si viene como porcentaje (> 3) se divide entre 100;
 *  - fechas ISO, dd/mm/aaaa [hh:mm] o número de serie de Excel;
 *  - códigos de catálogo en mayúsculas, sin acentos ni espacios repetidos.
 */
final class Normalizador
{
    public static function monto(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $limpio = str_replace([',', '$', ' '], '', trim($valor));
        if (preg_match('/^-?\d+(\.\d+)?$/', $limpio) !== 1) {
            return null;
        }
        try {
            $d = BigDecimal::of($limpio);
            if ($d->strippedOfTrailingZeros()->getScale() > 2) {
                return null;
            }

            return (string) $d->toScale(2, RoundingMode::Unnecessary);
        } catch (Throwable) {
            return null;
        }
    }

    /** Monto opcional: vacío = «0.00». */
    public static function montoOCero(?string $valor): ?string
    {
        return $valor === null || trim($valor) === '' ? '0.00' : self::monto($valor);
    }

    /** @return array{0: string|null, 1: bool} [tasa fracción escala 12, convertida desde porcentaje] */
    public static function tasa(?string $valor): array
    {
        if ($valor === null) {
            return [null, false];
        }
        $limpio = str_replace(['%', ',', ' '], '', trim($valor));
        if (preg_match('/^\d+(\.\d+)?$/', $limpio) !== 1) {
            return [null, false];
        }
        $d = BigDecimal::of($limpio);
        $porcentaje = $d->isGreaterThan(3);
        if ($porcentaje) {
            $d = $d->dividedBy(100, 12, RoundingMode::HalfEven);
        }

        return [(string) $d->toScale(12, RoundingMode::HalfEven), $porcentaje];
    }

    public static function fecha(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $v = trim($valor);
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $v) === 1) {
                $f = CarbonImmutable::createFromFormat('!Y-m-d', substr($v, 0, 10));
                if ($f !== null && $f->format('Y-m-d') !== substr($v, 0, 10)) {
                    return null;
                }
            } elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $v, $m) === 1) {
                $texto = sprintf('%02d/%02d/%s', $m[1], $m[2], $m[3]);
                $f = CarbonImmutable::createFromFormat('!d/m/Y', $texto);
                if ($f !== null && $f->format('d/m/Y') !== $texto) {
                    return null;
                }
            } elseif (preg_match('/^\d{5}(\.\d+)?$/', $v) === 1) {
                // Número de serie de Excel (base 1899-12-30).
                $f = CarbonImmutable::create(1899, 12, 30)?->addDays((int) $v);
            } else {
                return null;
            }
        } catch (Throwable) {
            return null;
        }
        if ($f === null || (int) $f->format('Y') < 1900 || (int) $f->format('Y') > 2200) {
            return null;
        }

        return $f->toDateString();
    }

    public static function entero(?string $valor): ?int
    {
        if ($valor === null) {
            return null;
        }
        $limpio = str_replace([',', ' '], '', trim($valor));
        if (preg_match('/^-?\d+(\.0+)?$/', $limpio) !== 1) {
            return null;
        }

        return (int) $limpio;
    }

    public static function codigo(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $c = Str::upper(Str::ascii(trim($valor)));
        $c = preg_replace('/\s+/', ' ', $c) ?? $c;

        return $c === '' ? null : mb_substr($c, 0, 150);
    }

    public static function siNo(?string $valor): bool
    {
        return in_array(self::codigo($valor), ['SI', 'S', '1', 'TRUE', 'VERDADERO', 'X'], true);
    }
}
