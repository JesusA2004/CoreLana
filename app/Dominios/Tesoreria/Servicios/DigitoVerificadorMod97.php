<?php

namespace App\Dominios\Tesoreria\Servicios;

/**
 * ISO/IEC 7064 MOD 97-10 (el mismo esquema del IBAN) sobre cadenas numéricas.
 *
 *   dígitos verificadores DD = 98 − ((N × 100) mod 97), con dos dígitos (01..97)
 *   validación: (N || DD) mod 97 = 1
 *
 * Detecta el 100 % de errores de un dígito y de transposición de dígitos adyacentes.
 * El módulo se calcula por bloques para soportar números de cualquier longitud sin bcmath.
 */
final class DigitoVerificadorMod97
{
    public static function calcular(string $numero): string
    {
        self::asegurarNumerico($numero);

        return str_pad((string) (98 - self::modulo($numero.'00')), 2, '0', STR_PAD_LEFT);
    }

    public static function esValido(string $numeroConVerificador): bool
    {
        if (! preg_match('/^\d{3,}$/', $numeroConVerificador)) {
            return false;
        }

        return self::modulo($numeroConVerificador) === 1;
    }

    public static function modulo(string $numero): int
    {
        self::asegurarNumerico($numero);
        $resto = 0;
        foreach (str_split($numero, 7) as $bloque) {
            $resto = ((int) ($resto.$bloque)) % 97;
        }

        return $resto;
    }

    private static function asegurarNumerico(string $numero): void
    {
        if (! preg_match('/^\d+$/', $numero)) {
            throw new \InvalidArgumentException('Solo se admiten cadenas numéricas.');
        }
    }
}
