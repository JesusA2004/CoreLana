<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Datos;

/**
 * Minimización y enmascarado de direcciones IP para el módulo de sesiones.
 *  - minimizar(): lo que se PERSISTE en historial_sesiones (IPv4 /24, IPv6 /48).
 *  - enmascarar(): lo que ve un usuario sin permiso de administración (IPv4 a.b.*.*, IPv6 a:b:*).
 */
final class DireccionIp
{
    public static function minimizar(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $o = explode('.', $ip);

            return "{$o[0]}.{$o[1]}.{$o[2]}.0";
        }

        $binario = @inet_pton($ip);

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false || $binario === false) {
            return null;
        }

        $red = inet_ntop(substr($binario, 0, 6).str_repeat("\0", 10));

        return $red === false ? null : $red;
    }

    public static function enmascarar(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $o = explode('.', $ip);

            return "{$o[0]}.{$o[1]}.*.*";
        }

        $binario = @inet_pton($ip);

        if ($binario === false || strlen($binario) !== 16) {
            return null;
        }

        $grupos = str_split(bin2hex($binario), 4);

        return ltrim($grupos[0], '0').':'.ltrim($grupos[1], '0').':*';
    }
}
