<?php

declare(strict_types=1);

namespace App\Nucleo\Api\OpenApi;

use Illuminate\Support\Str;

/**
 * Traduce docs/api/openapi.json a TypeScript (resources/js/types/api.generated.ts).
 *
 *  - components.schemas → `export type <Nombre> = ...` (Decimal = string: los montos nunca son number).
 *  - Cada operación → interfaces `<Operacion>Ruta`, `<Operacion>Consulta` y `<Operacion>Cuerpo` (solo las
 *    que tienen campos) y una entrada en el mapa `OperacionesApi` / constante `operacionesApi`
 *    (método, ruta, permiso, idempotente) para que el cliente tipado no repita URLs a mano.
 *  - Tipos comunes del contrato: `Sobre<T>`, `PaginaCursor<T>` (docs/arquitectura.md, "Paginación").
 *
 * Determinista (orden de operationId) para que el diff en git muestre solo cambios del contrato.
 */
final class GeneradorTiposTs
{
    /** @var array<string, mixed> */
    private array $documento = [];

    /**
     * @param  array<string, mixed>  $documento  OpenAPI decodificado
     */
    public function generar(array $documento): string
    {
        $this->documento = $documento;
        $l = [];
        $l[] = '/* eslint-disable */';
        $l[] = '// ARCHIVO GENERADO — no editar. Fuente: docs/api/openapi.json';
        $l[] = '// Regenerar: php artisan corelana:api:openapi && php artisan corelana:api:tipos';
        $l[] = '';
        $l[] = '/** Monto o tasa como cadena decimal ("1500.50", "0.600000000000"). Nunca number. */';
        $l[] = 'export type Decimal = string;';
        $l[] = '/** Identificador público (UUIDv7). Nunca se exponen ids internos. */';
        $l[] = 'export type Uuid = string;';
        $l[] = '';
        $l[] = '/** Recurso único: `{ data: T }`. */';
        $l[] = 'export interface Sobre<T> {';
        $l[] = '    data: T;';
        $l[] = '}';
        $l[] = '';
        $l[] = '/** Metadatos estándar de paginación por cursor (`?cursor=<meta.siguiente>`). */';
        $l[] = 'export interface MetaCursor {';
        $l[] = '    siguiente: string | null;';
        $l[] = '    anterior: string | null;';
        $l[] = '    por_pagina: number;';
        $l[] = '    hay_mas: boolean;';
        $l[] = '    /** Alias heredado en algunos listados. */';
        $l[] = '    siguiente_cursor?: string | null;';
        $l[] = '    [extra: string]: unknown;';
        $l[] = '}';
        $l[] = '';
        $l[] = '/** Listado paginado por cursor: `{ data: T[], meta: MetaCursor }` (+ `siguiente` heredado en la raíz). */';
        $l[] = 'export interface PaginaCursor<T> {';
        $l[] = '    data: T[];';
        $l[] = '    meta: MetaCursor;';
        $l[] = '    siguiente?: string | null;';
        $l[] = '}';
        $l[] = '';

        /** @var array<string, mixed> $esquemas */
        $esquemas = $documento['components']['schemas'] ?? [];
        ksort($esquemas);
        foreach ($esquemas as $nombre => $esquema) {
            if ($nombre === 'Decimal') {
                continue;
            }
            if (is_array($esquema) && isset($esquema['description']) && is_string($esquema['description'])) {
                $l[] = '/** '.self::comentario($esquema['description']).' */';
            }
            $l[] = 'export type '.self::identificador((string) $nombre).' = '.$this->tipo(is_array($esquema) ? $esquema : [], 0).';';
            $l[] = '';
        }

        $operaciones = [];
        /** @var array<string, array<string, mixed>> $rutas */
        $rutas = $documento['paths'] ?? [];
        foreach ($rutas as $ruta => $metodos) {
            foreach ($metodos as $metodo => $op) {
                if (! is_array($op) || ! isset($op['operationId'])) {
                    continue;
                }
                $operaciones[(string) $op['operationId']] = [strtoupper((string) $metodo), (string) $ruta, $op];
            }
        }
        ksort($operaciones);

        $mapa = [];
        $constante = [];
        foreach ($operaciones as $id => [$metodo, $ruta, $op]) {
            $base = self::identificador(str_replace(['.', '-'], ' ', $id));
            $grupos = ['path' => [], 'query' => []];
            foreach (($op['parameters'] ?? []) as $p) {
                $p = $this->resolver(is_array($p) ? $p : []);
                $en = $p['in'] ?? null;
                if (isset($grupos[$en]) && isset($p['name'])) {
                    $grupos[$en][(string) $p['name']] = ['esquema' => is_array($p['schema'] ?? null) ? $p['schema'] : [], 'requerido' => (bool) ($p['required'] ?? false)];
                }
            }
            $cuerpo = $op['requestBody']['content']['application/json']['schema']
                ?? $op['requestBody']['content']['multipart/form-data']['schema'] ?? null;

            $titulo = trim(($op['summary'] ?? $id).' — '.$metodo.' '.$ruta.(isset($op['x-permiso']) ? ' (permiso '.$op['x-permiso'].')' : ''));
            $tipos = ['ruta' => 'Record<string, never>', 'consulta' => 'Record<string, never>', 'cuerpo' => 'never'];
            if ($grupos['path'] !== []) {
                $l[] = '/** '.self::comentario($titulo).' */';
                $l[] = 'export interface '.$base.'Ruta '.$this->objeto($grupos['path'], 0);
                $tipos['ruta'] = $base.'Ruta';
            }
            if ($grupos['query'] !== []) {
                $l[] = '/** '.self::comentario($titulo).' */';
                $l[] = 'export interface '.$base.'Consulta '.$this->objeto($grupos['query'], 0);
                $tipos['consulta'] = $base.'Consulta';
            }
            if (is_array($cuerpo)) {
                $cuerpo = $this->resolver($cuerpo);
                $l[] = '/** '.self::comentario($titulo).' */';
                if (($cuerpo['type'] ?? null) === 'object' || isset($cuerpo['properties'])) {
                    $props = [];
                    $requeridos = is_array($cuerpo['required'] ?? null) ? $cuerpo['required'] : [];
                    foreach (($cuerpo['properties'] ?? []) as $n => $e) {
                        $props[(string) $n] = ['esquema' => is_array($e) ? $e : [], 'requerido' => in_array($n, $requeridos, true)];
                    }
                    $l[] = 'export interface '.$base.'Cuerpo '.$this->objeto($props, 0);
                } else {
                    $l[] = 'export type '.$base.'Cuerpo = '.$this->tipo($cuerpo, 0).';';
                }
                $tipos['cuerpo'] = $base.'Cuerpo';
            }
            if ($tipos['ruta'] !== 'Record<string, never>' || $tipos['consulta'] !== 'Record<string, never>' || $tipos['cuerpo'] !== 'never') {
                $l[] = '';
            }

            $mapa[] = '    '.self::cadena($id).': { ruta: '.$tipos['ruta'].'; consulta: '.$tipos['consulta'].'; cuerpo: '.$tipos['cuerpo'].' };';
            $constante[] = '    '.self::cadena($id).': { metodo: '.self::cadena($metodo).', ruta: '.self::cadena($ruta)
                .', permiso: '.(isset($op['x-permiso']) ? self::cadena((string) $op['x-permiso']) : 'null')
                .', idempotente: '.(! empty($op['x-idempotente']) ? 'true' : 'false').' },';
        }

        $l[] = '/** Parámetros de ruta, consulta y cuerpo por operationId. */';
        $l[] = 'export interface OperacionesApi {';
        array_push($l, ...$mapa);
        $l[] = '}';
        $l[] = '';
        $l[] = '/** Método, ruta (relativa al servidor), permiso exigido e idempotencia por operationId. */';
        $l[] = 'export const operacionesApi = {';
        array_push($l, ...$constante);
        $l[] = '} as const;';
        $l[] = '';
        $l[] = 'export type OperacionApi = keyof OperacionesApi;';
        $l[] = '';

        return implode("\n", $l);
    }

    /**
     * @param  array<string, array{esquema: array<string, mixed>, requerido: bool}>  $props
     */
    private function objeto(array $props, int $nivel): string
    {
        ksort($props);
        $sangria = str_repeat('    ', $nivel + 1);
        $l = ['{'];
        foreach ($props as $nombre => $p) {
            $e = $this->resolver($p['esquema']);
            if (isset($e['description']) && is_string($e['description'])) {
                $l[] = $sangria.'/** '.self::comentario($e['description']).' */';
            }
            $l[] = $sangria.self::propiedad((string) $nombre).($p['requerido'] ? '' : '?').': '.$this->tipo($e, $nivel + 1).';';
        }
        $l[] = str_repeat('    ', $nivel).'}';

        return implode("\n", $l);
    }

    /**
     * @param  array<string, mixed>  $e
     */
    private function tipo(array $e, int $nivel): string
    {
        if (isset($e['$ref']) && is_string($e['$ref'])) {
            $nombre = (string) Str::afterLast($e['$ref'], '/');

            return $nombre === 'Decimal' ? 'Decimal' : self::identificador($nombre);
        }
        foreach (['oneOf', 'anyOf'] as $clave) {
            if (isset($e[$clave]) && is_array($e[$clave])) {
                return self::union(array_map(fn ($x) => $this->tipo(is_array($x) ? $x : [], $nivel), $e[$clave]));
            }
        }
        if (isset($e['allOf']) && is_array($e['allOf'])) {
            return implode(' & ', array_map(fn ($x) => $this->tipo(is_array($x) ? $x : [], $nivel), $e['allOf']));
        }
        if (isset($e['enum']) && is_array($e['enum'])) {
            return self::union(array_map(fn ($v) => $v === null ? 'null' : (is_string($v) ? self::cadena($v) : json_encode($v, JSON_THROW_ON_ERROR)), $e['enum']));
        }
        if (array_key_exists('const', $e)) {
            return is_string($e['const']) ? self::cadena($e['const']) : (string) json_encode($e['const'], JSON_THROW_ON_ERROR);
        }
        $tipos = $e['type'] ?? null;
        if (is_array($tipos)) {
            return self::union(array_map(fn ($t) => $this->tipo(['type' => $t] + $e, $nivel), $tipos));
        }

        return match ($tipos) {
            'string' => ($e['format'] ?? null) === 'decimal' ? 'Decimal' : (($e['format'] ?? null) === 'uuid' ? 'Uuid' : (($e['format'] ?? null) === 'binary' ? 'Blob' : 'string')),
            'integer', 'number' => 'number',
            'boolean' => 'boolean',
            'null' => 'null',
            'array' => (function () use ($e, $nivel) {
                $item = $this->tipo(is_array($e['items'] ?? null) ? $e['items'] : [], $nivel);

                return str_contains($item, ' ') || str_contains($item, '|') ? 'Array<'.$item.'>' : $item.'[]';
            })(),
            'object' => $this->tipoObjeto($e, $nivel),
            default => isset($e['properties']) ? $this->tipoObjeto($e, $nivel) : 'unknown',
        };
    }

    /**
     * @param  array<string, mixed>  $e
     */
    private function tipoObjeto(array $e, int $nivel): string
    {
        $propiedades = is_array($e['properties'] ?? null) ? $e['properties'] : [];
        if ($propiedades === []) {
            $adicional = $e['additionalProperties'] ?? null;

            return is_array($adicional) ? 'Record<string, '.$this->tipo($adicional, $nivel).'>' : 'Record<string, unknown>';
        }
        $requeridos = is_array($e['required'] ?? null) ? $e['required'] : [];
        $props = [];
        foreach ($propiedades as $n => $sub) {
            $props[(string) $n] = ['esquema' => is_array($sub) ? $sub : [], 'requerido' => in_array($n, $requeridos, true)];
        }

        return $this->objeto($props, $nivel);
    }

    /**
     * Resuelve un $ref local a components (parámetros y esquemas de cuerpo); los $ref a schemas se
     * conservan como nombre de tipo en tipo().
     *
     * @param  array<string, mixed>  $e
     * @return array<string, mixed>
     */
    private function resolver(array $e): array
    {
        $ref = $e['$ref'] ?? null;
        if (! is_string($ref) || ! str_starts_with($ref, '#/components/') || str_starts_with($ref, '#/components/schemas/')) {
            return $e;
        }
        $nodo = $this->documento;
        foreach (explode('/', substr($ref, 2)) as $parte) {
            $nodo = is_array($nodo) ? ($nodo[$parte] ?? null) : null;
        }

        return is_array($nodo) ? $nodo : [];
    }

    /** @param  list<string>|array<int, string>  $partes */
    private static function union(array $partes): string
    {
        $partes = array_values(array_unique($partes));

        return $partes === [] ? 'unknown' : implode(' | ', $partes);
    }

    private static function identificador(string $texto): string
    {
        $limpio = Str::studly(Str::ascii((string) preg_replace('/[^A-Za-z0-9_ ]+/', ' ', $texto)));

        return preg_match('/^[0-9]/', $limpio) === 1 ? 'T'.$limpio : ($limpio === '' ? 'Anonimo' : $limpio);
    }

    private static function propiedad(string $nombre): string
    {
        return preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $nombre) === 1 ? $nombre : self::cadena($nombre);
    }

    private static function cadena(string $valor): string
    {
        return "'".str_replace(['\\', "'", "\n"], ['\\\\', "\\'", ' '], $valor)."'";
    }

    private static function comentario(string $texto): string
    {
        return trim(str_replace(['*/', "\n", "\r"], ['* /', ' ', ''], $texto));
    }
}
