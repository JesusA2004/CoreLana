<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Comité de crédito (de empresa o de sucursal) con quórum.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $sucursal_id
 * @property string $nombre
 * @property int $quorum
 * @property bool $activo
 * @property int|null $creado_por
 */
class Comite extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'comites';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['quorum' => 'integer', 'activo' => 'boolean'];
    }

    /** @return HasMany<MiembroComite, $this> */
    public function miembros(): HasMany
    {
        return $this->hasMany(MiembroComite::class, 'comite_id');
    }

    /** @return HasMany<SesionComite, $this> */
    public function sesiones(): HasMany
    {
        return $this->hasMany(SesionComite::class, 'comite_id');
    }
}
