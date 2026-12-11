<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Catálogo de motivos de rechazo por empresa (categoría: perfil_crediticio, documentacion,
 * capacidad_pago, buro, pld, otro). Se desactiva, nunca se borra (los rechazos lo referencian).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property string $categoria
 * @property bool $activo
 * @property int|null $creado_por
 */
class MotivoRechazo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const CATEGORIAS = ['perfil_crediticio', 'documentacion', 'capacidad_pago', 'buro', 'pld', 'otro'];

    protected $table = 'motivos_rechazo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }
}
