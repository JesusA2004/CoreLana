<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Contratos;

use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\FormatoReporte;

/**
 * Definición de un tipo de reporte del registro (RegistroReportes). Las de este dominio se registran
 * solas; las de otros dominios con:  $this->app->tag([MiReporte::class], DefinicionReporte::ETIQUETA);
 *
 * Reglas del motor:
 *  - filas() es un GENERADOR (cursor/keyset por lotes) sobre la conexión $contexto->conexion
 *    (`reportes`, réplica): nunca cargar el rango completo en memoria.
 *  - Cada fila es un arreglo clave_columna => valor (montos como cadena decimal, fechas 'Y-m-d').
 *  - Debe respetar $contexto->orden (columnas de ordenables()) para que los subtotales por grupo
 *    funcionen en streaming, y filtrar SIEMPRE por $contexto->empresaId y $contexto->sucursales.
 *  - Los layouts fijos (compatibles Lendus) no admiten vistas personalizadas.
 */
interface DefinicionReporte
{
    public const ETIQUETA = 'reportes.definiciones';

    public function clave(): string;

    public function nombre(): string;

    public function descripcion(): string;

    /** Permiso para solicitarlo (`reportes.<clave>.solicitar`). */
    public function permiso(): string;

    /**
     * Reglas de validación de Laravel para los parámetros.
     *
     * @return array<string, mixed>
     */
    public function reglas(): array;

    /**
     * Catálogo de columnas (orden por omisión).
     *
     * @return list<Columna>
     */
    public function columnas(): array;

    /**
     * Columnas por las que se puede ordenar/agrupar.
     *
     * @return list<string>
     */
    public function ordenables(): array;

    /**
     * Diseño por omisión: ['columnas' => [...claves], 'agrupar' => [...], 'orden' => [['columna','asc']]].
     *
     * @return array<string, mixed>
     */
    public function disenoPredeterminado(): array;

    public function esLayoutFijo(): bool;

    public function nombreHoja(): string;

    /**
     * @return list<FormatoReporte>
     */
    public function formatos(): array;

    /**
     * Filas de título sobre los encabezados (layouts Lendus: razón social, sucursales, título con rango).
     * null = encabezado estándar de CoreLana (marca, título, filtros).
     *
     * @return list<list<string|null>>|null
     */
    public function filasTitulo(ContextoReporte $contexto): ?array;

    /** Total estimado de filas (para el progreso); null si no es barato calcularlo. */
    public function contar(ContextoReporte $contexto): ?int;

    /**
     * @return iterable<int, array<string, mixed>>
     */
    public function filas(ContextoReporte $contexto): iterable;
}
