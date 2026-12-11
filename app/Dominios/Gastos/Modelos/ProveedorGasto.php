<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Proveedor de gastos. RFC cifrado (cast encrypted) + hash HMAC por empresa + máscara para mostrar.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $nombre
 * @property string|null $rfc_cifrado
 * @property string|null $rfc_hash
 * @property string|null $rfc_mascara
 * @property bool $activo
 * @property int|null $creado_por
 */
class ProveedorGasto extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'proveedores_gasto';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['rfc_cifrado', 'rfc_hash'];

    protected function casts(): array
    {
        return [
            'rfc_cifrado' => 'encrypted',
            'activo' => 'boolean',
            'creado_por' => 'integer',
        ];
    }
}
