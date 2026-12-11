<?php

declare(strict_types=1);

namespace App\Nucleo\Retencion;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Escribe registros_retencion (solo INSERT; la tabla es inmutable). Una fila por tabla y
 * política en cada ejecución: es el registro de "qué se depuró de cada tabla".
 */
final class RegistrosRetencion
{
    /**
     * @param  array{tabla: string, politica: string, accion: string, modo: string, resultado: string, filas_candidatas?: int, filas_eliminadas?: int, filas_archivadas?: int, lotes?: int, desde?: string|null, hasta?: string|null, duracion_ms?: int, archivo?: string|null, hash_sha256?: string|null, error?: string|null, metadatos?: array<string, mixed>|null, ejecutado_por?: int|null}  $datos
     */
    public function registrar(array $datos): string
    {
        $uuid = (string) Str::uuid7();

        DB::table('registros_retencion')->insert([
            'uuid' => $uuid,
            'tabla' => $datos['tabla'],
            'politica' => $datos['politica'],
            'accion' => $datos['accion'],
            'modo' => $datos['modo'],
            'resultado' => $datos['resultado'],
            'filas_candidatas' => $datos['filas_candidatas'] ?? 0,
            'filas_eliminadas' => $datos['filas_eliminadas'] ?? 0,
            'filas_archivadas' => $datos['filas_archivadas'] ?? 0,
            'lotes' => $datos['lotes'] ?? 0,
            'desde' => $datos['desde'] ?? null,
            'hasta' => $datos['hasta'] ?? null,
            'duracion_ms' => $datos['duracion_ms'] ?? 0,
            'archivo' => $datos['archivo'] ?? null,
            'hash_sha256' => $datos['hash_sha256'] ?? null,
            'error' => isset($datos['error']) ? mb_substr($datos['error'], 0, 2000) : null,
            'metadatos' => isset($datos['metadatos']) ? json_encode($datos['metadatos'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'ejecutado_por' => $datos['ejecutado_por'] ?? null,
            'ejecutado_en' => now(),
        ]);

        return $uuid;
    }
}
