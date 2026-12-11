<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Monto máximo que un rol o un usuario puede autorizar para un permiso.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $permission_id
 * @property int|null $role_id
 * @property int|null $usuario_id
 * @property BigDecimal $monto_maximo
 * @property string $moneda
 * @property bool $activo
 */
class LimiteAutorizacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'limites_autorizacion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['monto_maximo' => CastDecimal::class.':2', 'activo' => 'boolean'];
    }
}
