<?php

namespace App\Dominios\Originacion\Modelos;

use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $comite_id
 * @property int $usuario_id
 * @property string $rol
 * @property bool $activo
 * @property-read User $usuario
 */
class MiembroComite extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'miembros_comite';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
