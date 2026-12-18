<?php

declare(strict_types=1);

namespace App\Nucleo\Api\Paginacion;

use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * Forma única de listados paginados por cursor en la API v1 (docs/arquitectura.md, "Paginación"):
 *
 *   { "data": [...], "meta": { "siguiente": "<cursor>|null", "anterior": "<cursor>|null",
 *                              "por_pagina": 50, "hay_mas": true } }
 *
 * La siguiente página se pide con `?cursor=<meta.siguiente>`. Sin conteo total (evita COUNT(*)).
 * Compatibilidad: los listados que ya devolvían `siguiente` en la raíz o `meta.siguiente_cursor`
 * los conservan como alias (`conAliasRaiz()` / `conAliasCursor()`).
 */
final class PaginaCursor
{
    /**
     * @param  CursorPaginator<array-key, mixed>  $pagina
     * @return array{siguiente: string|null, anterior: string|null, por_pagina: int, hay_mas: bool}
     */
    public static function meta(CursorPaginator $pagina): array
    {
        $siguiente = $pagina->nextCursor()?->encode();

        return [
            'siguiente' => $siguiente,
            'anterior' => $pagina->previousCursor()?->encode(),
            'por_pagina' => $pagina->perPage(),
            'hay_mas' => $siguiente !== null,
        ];
    }

    /**
     * Respuesta completa: `data` + `meta` estándar (+ claves extra de `meta`).
     *
     * @param  CursorPaginator<array-key, mixed>  $pagina
     * @param  array<array-key, mixed>  $datos
     * @param  array<string, mixed>  $metaExtra
     * @return array{data: list<mixed>, meta: array<string, mixed>}
     */
    public static function respuesta(CursorPaginator $pagina, array $datos, array $metaExtra = []): array
    {
        return ['data' => array_values($datos), 'meta' => self::meta($pagina) + $metaExtra];
    }

    /**
     * Igual que respuesta() y conserva `siguiente` en la raíz (forma anterior de Caja, Pagos, Desembolsos, Reportes).
     *
     * @param  CursorPaginator<array-key, mixed>  $pagina
     * @param  array<array-key, mixed>  $datos
     * @param  array<string, mixed>  $metaExtra
     * @return array<string, mixed>
     */
    public static function conAliasRaiz(CursorPaginator $pagina, array $datos, array $metaExtra = []): array
    {
        $r = self::respuesta($pagina, $datos, $metaExtra);

        return $r + ['siguiente' => $r['meta']['siguiente']];
    }

    /**
     * Igual que respuesta() y conserva `meta.siguiente_cursor` (forma anterior de Revisiones, Rutas, Seguridad, Sincronización).
     *
     * @param  CursorPaginator<array-key, mixed>  $pagina
     * @param  array<array-key, mixed>  $datos
     * @param  array<string, mixed>  $metaExtra
     * @return array{data: list<mixed>, meta: array<string, mixed>}
     */
    public static function conAliasCursor(CursorPaginator $pagina, array $datos, array $metaExtra = []): array
    {
        $meta = self::meta($pagina);

        return ['data' => array_values($datos), 'meta' => $meta + ['siguiente_cursor' => $meta['siguiente']] + $metaExtra];
    }
}
