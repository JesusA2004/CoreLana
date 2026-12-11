<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Importe con letra en español (México) para recibos: «MIL DOSCIENTOS TREINTA Y CUATRO PESOS 56/100 M.N.».
 * Sin float: trabaja sobre la representación decimal exacta (escala 2).
 *
 * Reglas: «UN PESO», «VEINTIÚN PESOS», «CIENTO UN», «CIEN», «UN MILLÓN DE PESOS» (millones exactos
 * llevan «DE»), «DOS MILLONES», «MIL» (no «UN MIL»), «UN MIL MILLONES» se expresa como «MIL MILLONES».
 */
final class NumeroALetras
{
    private const UNIDADES = ['', 'UN', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE', 'DIEZ',
        'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISÉIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE',
        'VEINTE', 'VEINTIÚN', 'VEINTIDÓS', 'VEINTITRÉS', 'VEINTICUATRO', 'VEINTICINCO', 'VEINTISÉIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE'];

    private const DECENAS = [3 => 'TREINTA', 4 => 'CUARENTA', 5 => 'CINCUENTA', 6 => 'SESENTA', 7 => 'SETENTA', 8 => 'OCHENTA', 9 => 'NOVENTA'];

    private const CENTENAS = [1 => 'CIENTO', 2 => 'DOSCIENTOS', 3 => 'TRESCIENTOS', 4 => 'CUATROCIENTOS', 5 => 'QUINIENTOS',
        6 => 'SEISCIENTOS', 7 => 'SETECIENTOS', 8 => 'OCHOCIENTOS', 9 => 'NOVECIENTOS'];

    /** «… PESOS 56/100 M.N.» */
    public static function pesos(BigDecimal|string $importe, string $singular = 'PESO', string $plural = 'PESOS', string $sufijo = 'M.N.'): string
    {
        $valor = Decimal::de($importe instanceof BigDecimal ? $importe : (string) $importe)->toScale(2, RoundingMode::HalfUp);
        if ($valor->isNegative()) {
            throw new InvalidArgumentException('El importe con letra no admite negativos.');
        }
        [$entero, $centavos] = explode('.', (string) $valor);
        $entero = ltrim($entero, '0');
        if (strlen($entero) > 15) {
            throw new InvalidArgumentException('Importe demasiado grande para expresarse con letra.');
        }

        if ($entero === '') {
            $letras = 'CERO '.$plural;
        } elseif ($entero === '1') {
            $letras = 'UN '.$singular;
        } else {
            $texto = self::entero($entero);
            // «UN MILLÓN DE PESOS», «DOS MILLONES DE PESOS»: cuando el entero termina en millones exactos.
            $de = strlen($entero) > 6 && substr($entero, -6) === '000000' ? ' DE' : '';
            $letras = $texto.$de.' '.$plural;
        }

        return $letras.' '.$centavos.'/100 '.$sufijo;
    }

    /** Número entero (cadena de dígitos sin ceros a la izquierda) en letras. */
    public static function entero(string $digitos): string
    {
        $digitos = ltrim($digitos, '0');
        if ($digitos === '') {
            return 'CERO';
        }
        $n = strlen($digitos);
        $millones = $n > 6 ? substr($digitos, 0, $n - 6) : '';
        $resto = $n > 6 ? substr($digitos, -6) : $digitos;

        $partes = [];
        if ($millones !== '' && ltrim($millones, '0') !== '') {
            $m = ltrim($millones, '0');
            $partes[] = $m === '1' ? 'UN MILLÓN' : self::hastaMillon($m).' MILLONES';
        }
        if (ltrim($resto, '0') !== '') {
            $partes[] = self::hastaMillon(ltrim($resto, '0'));
        }

        return implode(' ', $partes);
    }

    /** 1 .. 999 999 (y miles de millones vía recursión en «millones»). */
    private static function hastaMillon(string $digitos): string
    {
        $digitos = ltrim($digitos, '0');
        $n = strlen($digitos);
        if ($n > 6) {
            // Más de 999 999 millones (p. ej. miles de millones): MIL MILLONES se arma en entero().
            return self::entero($digitos);
        }
        $miles = $n > 3 ? (int) substr($digitos, 0, $n - 3) : 0;
        $cientos = (int) ($n > 3 ? substr($digitos, -3) : $digitos);

        $partes = [];
        if ($miles > 0) {
            $partes[] = $miles === 1 ? 'MIL' : self::centenas($miles).' MIL';
        }
        if ($cientos > 0) {
            $partes[] = self::centenas($cientos);
        }

        return implode(' ', $partes);
    }

    /** 1 .. 999 (apócope «UN» / «VEINTIÚN» / «… Y UN»: se usa ante sustantivo). */
    private static function centenas(int $n): string
    {
        if ($n === 100) {
            return 'CIEN';
        }
        $c = intdiv($n, 100);
        $resto = $n % 100;
        $partes = [];
        if ($c > 0) {
            $partes[] = self::CENTENAS[$c];
        }
        if ($resto > 0) {
            $partes[] = self::decenas($resto);
        }

        return implode(' ', $partes);
    }

    private static function decenas(int $n): string
    {
        if ($n < 30) {
            return self::UNIDADES[$n];
        }
        $d = intdiv($n, 10);
        $u = $n % 10;

        return self::DECENAS[$d].($u > 0 ? ' Y '.self::UNIDADES[$u] : '');
    }
}
