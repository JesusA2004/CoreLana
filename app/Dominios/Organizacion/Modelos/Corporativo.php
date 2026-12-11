<?php

namespace App\Dominios\Organizacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $uuid
 * @property string $nombre
 * @property string $clave
 * @property bool $activo
 */
class Corporativo extends Model
{
    use TieneUuidPublico;

    protected $table = 'corporativos';

    protected $guarded = ['id', 'uuid'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    /**
     * @return HasMany<Empresa, $this>
     */
    public function empresas(): HasMany
    {
        return $this->hasMany(Empresa::class);
    }
}
