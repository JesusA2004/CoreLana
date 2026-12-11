<?php

declare(strict_types=1);

namespace App\Nucleo\Rendimiento;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Elimina el N+1 de los presentadores que traducen llaves foráneas internas a uuid públicos
 * (docs/rendimiento.md).
 *
 * Patrón: un presentador resuelve `sucursal_id → sucursales.uuid` con una consulta por campo y fila;
 * una página de 50 filas con 5 referencias = 250 consultas. Con la precarga:
 *
 *   PrecargaUuids::lista($pagina->items(), ['sucursal_id' => 'sucursales', 'promotor_usuario_id' => 'users'],
 *       fn (Grupo $g) => Presentador::grupo($g));
 *
 * se hace UNA consulta por tabla (`WHERE id IN (...)`) y el presentador consulta primero el mapa con
 * PrecargaUuids::uuid($tabla, $id, $respaldo); fuera de lista() el respaldo conserva el comportamiento
 * original (consulta puntual). El mapa vive solo durante lista() (sin caché entre solicitudes).
 */
final class PrecargaUuids
{
    /** @var array<string, array<int, string|null>> */
    private static array $mapa = [];

    /**
     * @template T of Model
     * @template R
     *
     * @param  iterable<T>  $modelos
     * @param  array<string, string>  $referencias  campo FK => tabla con columna uuid
     * @param  Closure(T): R  $presentar
     * @return list<R>
     */
    public static function lista(iterable $modelos, array $referencias, Closure $presentar): array
    {
        $modelos = is_array($modelos) ? array_values($modelos) : iterator_to_array($modelos, false);
        $anterior = self::$mapa;
        self::precargar($modelos, $referencias);

        try {
            return array_map($presentar, $modelos);
        } finally {
            self::$mapa = $anterior;
        }
    }

    /**
     * Ejecuta $bloque (p. ej. `Recurso::collection($pagina)->response()`, que serializa en el acto)
     * con las referencias de $modelos precargadas.
     *
     * @template R
     *
     * @param  iterable<Model>  $modelos
     * @param  array<string, string>  $referencias
     * @param  Closure(): R  $bloque
     * @return R
     */
    public static function durante(iterable $modelos, array $referencias, Closure $bloque): mixed
    {
        $modelos = is_array($modelos) ? array_values($modelos) : iterator_to_array($modelos, false);
        $anterior = self::$mapa;
        self::precargar($modelos, $referencias);

        try {
            return $bloque();
        } finally {
            self::$mapa = $anterior;
        }
    }

    /**
     * @param  list<Model>  $modelos
     * @param  array<string, string>  $referencias
     */
    private static function precargar(array $modelos, array $referencias): void
    {
        $ids = [];
        foreach ($modelos as $modelo) {
            // getAttributes(): un campo ausente en este modelo (strict mode) simplemente no se precarga.
            $atributos = $modelo->getAttributes();
            foreach ($referencias as $campo => $tabla) {
                $id = $atributos[$campo] ?? null;
                if ($id !== null && ! isset(self::$mapa[$tabla][(int) $id])) {
                    $ids[$tabla][(int) $id] = null;
                }
            }
        }

        foreach ($ids as $tabla => $faltantes) {
            foreach (DB::table($tabla)->whereIn('id', array_keys($faltantes))->pluck('uuid', 'id') as $id => $uuid) {
                $faltantes[(int) $id] = $uuid === null ? null : (string) $uuid;
            }
            self::$mapa[$tabla] = (self::$mapa[$tabla] ?? []) + $faltantes;
        }
    }

    /**
     * uuid precargado o, si no hay precarga para ese id, el resultado de $respaldo (consulta puntual).
     *
     * @param  Closure(): mixed  $respaldo
     */
    public static function uuid(string $tabla, ?int $id, Closure $respaldo): ?string
    {
        if ($id === null) {
            return null;
        }
        if (isset(self::$mapa[$tabla]) && array_key_exists($id, self::$mapa[$tabla])) {
            return self::$mapa[$tabla][$id];
        }

        $uuid = $respaldo();

        return $uuid === null ? null : (string) $uuid;
    }
}
