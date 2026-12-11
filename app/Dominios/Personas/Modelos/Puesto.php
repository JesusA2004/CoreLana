<?php

namespace App\Dominios\Personas\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla puestos (dominio Personas).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $uuid
 * @property string $clave
 * @property string $nombre
 * @property int|null $people_id
 * @property bool $activo
 */
class Puesto extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'puestos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }
}
