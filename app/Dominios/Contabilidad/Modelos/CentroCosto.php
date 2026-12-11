<?php

namespace App\Dominios\Contabilidad\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Database\Factories\Contabilidad\CentroCostoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CentroCosto extends Model
{
    /** @use HasFactory<CentroCostoFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'centros_costos';

    protected $guarded = ['id', 'uuid'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    protected static function newFactory(): CentroCostoFactory
    {
        return CentroCostoFactory::new();
    }
}
