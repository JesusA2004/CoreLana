<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

use App\Dominios\Seguridad\Modelos\Permiso;
use App\Nucleo\Seguridad\CatalogoPermisos;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Descubre app/Dominios/* /Permisos.php (implementan CatalogoPermisos) y hace upsert
 * idempotente en `permissions` (guard web). Nunca borra salvo que se pida explícitamente.
 */
final class SincronizadorPermisos
{
    public const PATRON_NOMBRE = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/';

    /**
     * @return array<class-string<CatalogoPermisos>, array<string, array{descripcion: string, sensible?: bool, por_monto?: bool, dual?: bool}>>
     */
    public function descubrir(): array
    {
        $catalogos = [];

        foreach (glob(app_path('Dominios/*/Permisos.php')) ?: [] as $archivo) {
            $dominio = basename(dirname($archivo));
            $clase = "App\\Dominios\\{$dominio}\\Permisos";

            if (! class_exists($clase) || ! is_subclass_of($clase, CatalogoPermisos::class)) {
                continue;
            }

            $catalogos[$clase] = $clase::definiciones();
        }

        ksort($catalogos);

        return $catalogos;
    }

    /**
     * @return array{creados: int, actualizados: int, sin_cambios: int, total: int, huerfanos: list<string>, eliminados: int}
     */
    public function sincronizar(bool $eliminarHuerfanos = false): array
    {
        $filas = [];

        foreach ($this->descubrir() as $clase => $definiciones) {
            foreach ($definiciones as $nombre => $def) {
                if (! preg_match(self::PATRON_NOMBRE, $nombre)) {
                    throw new LogicException("Permiso con nombre inválido en {$clase}: {$nombre} (formato <dominio>.<recurso>.<accion>)");
                }

                if (isset($filas[$nombre])) {
                    throw new LogicException("Permiso duplicado entre catálogos: {$nombre}");
                }

                if (trim($def['descripcion']) === '') {
                    throw new LogicException("Permiso sin descripción: {$nombre}");
                }

                $filas[$nombre] = [
                    'name' => $nombre,
                    'guard_name' => Permiso::GUARD,
                    'dominio' => explode('.', $nombre)[0],
                    'descripcion' => mb_substr($def['descripcion'], 0, 300),
                    'sensible' => (bool) ($def['sensible'] ?? false),
                    'por_monto' => (bool) ($def['por_monto'] ?? false),
                    'dual' => (bool) ($def['dual'] ?? false),
                ];
            }
        }

        return DB::transaction(function () use ($filas, $eliminarHuerfanos): array {
            $existentes = DB::table('permissions')->where('guard_name', Permiso::GUARD)
                ->get(['name', 'dominio', 'descripcion', 'sensible', 'por_monto', 'dual'])
                ->keyBy('name');

            $creados = $actualizados = $sinCambios = 0;
            $ahora = now();
            $upsert = [];

            foreach ($filas as $nombre => $fila) {
                $actual = $existentes->get($nombre);

                if ($actual === null) {
                    $creados++;
                } elseif ($actual->dominio === $fila['dominio'] && $actual->descripcion === $fila['descripcion']
                    && (bool) $actual->sensible === $fila['sensible'] && (bool) $actual->por_monto === $fila['por_monto'] && (bool) $actual->dual === $fila['dual']) {
                    $sinCambios++;

                    continue;
                } else {
                    $actualizados++;
                }

                $upsert[] = $fila + ['created_at' => $ahora, 'updated_at' => $ahora];
            }

            foreach (array_chunk($upsert, 500) as $lote) {
                DB::table('permissions')->upsert($lote, ['name', 'guard_name'], ['dominio', 'descripcion', 'sensible', 'por_monto', 'dual', 'updated_at']);
            }

            /** @var list<string> $huerfanos */
            $huerfanos = array_values(array_diff($existentes->keys()->all(), array_keys($filas)));
            $eliminados = 0;

            if ($eliminarHuerfanos && $huerfanos !== []) {
                $eliminados = DB::table('permissions')->where('guard_name', Permiso::GUARD)->whereIn('name', $huerfanos)->delete();
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return [
                'creados' => $creados,
                'actualizados' => $actualizados,
                'sin_cambios' => $sinCambios,
                'total' => count($filas),
                'huerfanos' => $huerfanos,
                'eliminados' => $eliminados,
            ];
        });
    }
}
