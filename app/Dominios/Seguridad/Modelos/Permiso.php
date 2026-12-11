<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Modelos;

use Spatie\Permission\Models\Permission;

/**
 * Permiso del catálogo global (sincronizado desde app/Dominios/* /Permisos.php).
 *
 * @property int $id
 * @property string $name
 * @property string $guard_name
 * @property string|null $dominio
 * @property string|null $descripcion
 * @property bool $sensible
 * @property bool $por_monto
 * @property bool $dual
 */
class Permiso extends Permission
{
    public const GUARD = 'web';

    protected function casts(): array
    {
        return ['sensible' => 'boolean', 'por_monto' => 'boolean', 'dual' => 'boolean'];
    }
}
