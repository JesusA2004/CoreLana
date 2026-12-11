<?php

namespace App\Dominios\Tesoreria\Servicios;

/**
 * CLABE (Clave Bancaria Estandarizada, Banxico): 18 dígitos.
 *
 *   BBB  PPP  CCCCCCCCCCC  D
 *   banco plaza  cuenta    dígito de control
 *
 * Dígito de control (algoritmo oficial):
 *   1. A cada uno de los primeros 17 dígitos se le asigna el factor de peso 3, 7, 1, 3, 7, 1…
 *   2. Se multiplica cada dígito por su factor y se toma el producto módulo 10.
 *   3. Se suman los resultados; A = suma módulo 10.
 *   4. Dígito de control = (10 − A) módulo 10.
 */
final class ValidadorClabe
{
    private const PESOS = [3, 7, 1];

    public static function normalizar(string $clabe): string
    {
        return (string) preg_replace('/[\s-]/', '', $clabe);
    }

    public static function digitoControl(string $primeros17): int
    {
        if (! preg_match('/^\d{17}$/', $primeros17)) {
            throw new \InvalidArgumentException('Se requieren exactamente 17 dígitos para calcular el dígito de control de la CLABE.');
        }

        $suma = 0;
        for ($i = 0; $i < 17; $i++) {
            $suma += ((int) $primeros17[$i] * self::PESOS[$i % 3]) % 10;
        }

        return (10 - ($suma % 10)) % 10;
    }

    public static function esValida(string $clabe): bool
    {
        $clabe = self::normalizar($clabe);
        if (! preg_match('/^\d{18}$/', $clabe)) {
            return false;
        }

        return self::digitoControl(substr($clabe, 0, 17)) === (int) $clabe[17];
    }

    public static function claveBanco(string $clabe): string
    {
        return substr(self::normalizar($clabe), 0, 3);
    }
}
