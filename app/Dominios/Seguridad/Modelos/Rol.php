<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Modelos;

use Spatie\Permission\Models\Role;

/**
 * Rol configurable por empresa (team = empresa_id).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $name
 * @property string $guard_name
 * @property string|null $descripcion
 * @property bool $es_base
 */
class Rol extends Role
{
    protected function casts(): array
    {
        return ['es_base' => 'boolean'];
    }
}
