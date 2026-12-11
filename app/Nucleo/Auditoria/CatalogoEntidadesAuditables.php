<?php

declare(strict_types=1);

namespace App\Nucleo\Auditoria;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Traduce entre el alias público de una entidad (snake_case del nombre del modelo: `credito`,
 * `sesion_caja`, `persona`) y la clase guardada en bitacoras_auditoria.recurso_tipo. La API nunca
 * expone nombres de clase internos.
 */
final class CatalogoEntidadesAuditables
{
    /** @var array<string, list<string>>|null */
    private static ?array $mapa = null;

    public static function alias(?string $clase): ?string
    {
        if ($clase === null || $clase === '') {
            return null;
        }

        return Str::snake(class_basename($clase));
    }

    /**
     * @return list<string> clases que comparten el alias (vacío si no existe)
     */
    public static function clases(string $alias): array
    {
        return self::mapa()[$alias] ?? [];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function mapa(): array
    {
        if (self::$mapa !== null) {
            return self::$mapa;
        }

        $mapa = [self::alias(User::class) ?? 'user' => [User::class]];
        foreach (glob(app_path('Dominios/*/Modelos/*.php')) ?: [] as $archivo) {
            $dominio = basename(dirname($archivo, 2));
            $clase = "App\\Dominios\\{$dominio}\\Modelos\\".basename($archivo, '.php');
            if (! class_exists($clase) || ! is_subclass_of($clase, Model::class)) {
                continue;
            }
            $mapa[(string) self::alias($clase)][] = $clase;
        }
        ksort($mapa);

        return self::$mapa = $mapa;
    }
}
