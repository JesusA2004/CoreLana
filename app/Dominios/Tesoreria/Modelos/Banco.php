<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave_banxico
 * @property string|null $codigo_spei
 * @property string $nombre
 * @property string|null $nombre_corto
 * @property bool $activo
 */
class Banco extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'bancos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $attributes = ['activo' => true];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }
}
