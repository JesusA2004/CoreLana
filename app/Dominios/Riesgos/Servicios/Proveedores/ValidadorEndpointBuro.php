<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios\Proveedores;

use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\CatalogoProveedorBuro;
use App\Dominios\Riesgos\Servicios\ParametrosRiesgos;

/**
 * Anti-SSRF y anti lectura arbitraria de archivos:
 *  - el endpoint debe ser https://, sin usuario/contraseña, query ni fragmento, puerto 443 (o el
 *    declarado en la allowlist como host:puerto) y su host debe estar EXACTAMENTE en
 *    proveedores_buro.hosts_permitidos[ambiente];
 *  - las rutas de certificados/llaves deben resolver dentro de ParametrosRiesgos::directorioSecretos().
 * Se valida al configurar y otra vez justo antes de cada llamada (defensa en profundidad).
 */
final class ValidadorEndpointBuro
{
    public function validar(CatalogoProveedorBuro $proveedor, string $ambiente, string $url): string
    {
        $url = trim($url);
        $partes = parse_url($url);
        if ($partes === false || ($partes['scheme'] ?? '') !== 'https' || ! isset($partes['host'])
            || isset($partes['user']) || isset($partes['pass']) || isset($partes['query']) || isset($partes['fragment'])) {
            throw new ErrorRiesgos('endpoint_no_permitido', 'El endpoint debe ser una URL https sin credenciales, parámetros ni fragmentos.');
        }

        $host = strtolower($partes['host']);
        $puerto = $partes['port'] ?? null;
        $permitidos = array_map('strtolower', $proveedor->hostsPara($ambiente));
        $llave = $puerto === null || $puerto === 443 ? $host : $host.':'.$puerto;
        if (! in_array($llave, $permitidos, true)) {
            throw new ErrorRiesgos('endpoint_no_permitido', 'El host del endpoint no está permitido para este proveedor y ambiente.', ['hosts_permitidos' => $permitidos]);
        }

        $ruta = $partes['path'] ?? '';
        if (str_contains($ruta, '..') || str_contains($ruta, '\\')) {
            throw new ErrorRiesgos('endpoint_no_permitido', 'La ruta del endpoint no es válida.');
        }

        return 'https://'.$llave.rtrim($ruta, '/');
    }

    /** Ruta absoluta del archivo de certificado/llave si está dentro del directorio de secretos. */
    public function rutaSecreto(string $ruta): string
    {
        $base = realpath(ParametrosRiesgos::directorioSecretos());
        $real = realpath($ruta);
        if ($base === false || $real === false || ! is_file($real)
            || ! str_starts_with(strtolower($real), strtolower(rtrim($base, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR))) {
            throw new ErrorRiesgos('secreto_no_permitido', 'El certificado o llave debe existir dentro del directorio de secretos del buró.');
        }

        return $real;
    }
}
