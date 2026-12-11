<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

/**
 * Enmascarado de destinos para bitácoras y vistas administrativas (nunca PII completa).
 */
final class Enmascarar
{
    public static function correo(string $correo): string
    {
        [$local, $dominio] = array_pad(explode('@', $correo, 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$dominio;
    }

    public static function telefono(string $telefono): string
    {
        $digitos = preg_replace('/\D/', '', $telefono) ?? '';

        return '******'.substr($digitos, -4);
    }

    public static function token(string $token): string
    {
        return substr($token, 0, 6).'…'.substr($token, -4);
    }
}
