<?php

namespace App\Dominios\Personas\Servicios;

/**
 * Enmascarado de PII para API/UI. Se aplica salvo que el usuario tenga
 * `personas.persona.ver_datos_sensibles`.
 *   CURP  ABCD900101HDFRRN09 -> ****************09
 *   Tel   5512345678         -> ******5678
 *
 *   Email juan.perez@x.com   -> j*********@x.com
 */
final class Enmascarador
{
    public static function ultimos(?string $valor, int $visibles = 2): ?string
    {
        if ($valor === null || $valor === '') {
            return $valor;
        }

        $largo = mb_strlen($valor);
        if ($largo <= $visibles) {
            return str_repeat('*', $largo);
        }

        return str_repeat('*', $largo - $visibles).mb_substr($valor, -$visibles);
    }

    public static function curp(?string $valor): ?string
    {
        return self::ultimos($valor, 2);
    }

    public static function rfc(?string $valor): ?string
    {
        return self::ultimos($valor, 3);
    }

    public static function telefono(?string $valor): ?string
    {
        return self::ultimos($valor, 4);
    }

    public static function correo(?string $valor): ?string
    {
        if ($valor === null || ! str_contains($valor, '@')) {
            return self::ultimos($valor, 2);
        }

        [$local, $dominio] = explode('@', $valor, 2);

        return mb_substr($local, 0, 1).str_repeat('*', max(mb_strlen($local) - 1, 1)).'@'.$dominio;
    }

    public static function contacto(string $tipo, ?string $valor): ?string
    {
        return $tipo === 'correo' ? self::correo($valor) : self::telefono($valor);
    }
}
