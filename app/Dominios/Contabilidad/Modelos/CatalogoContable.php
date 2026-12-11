<?php

namespace App\Dominios\Contabilidad\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Database\Factories\Contabilidad\CatalogoContableFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Catálogo de cuentas versionado por empresa. Solo uno vigente por empresa
 * (índice único parcial catalogos_contables_un_vigente).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $nombre
 * @property int $version
 * @property bool $vigente
 * @property bool $es_plantilla
 * @property string|null $descripcion
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CatalogoContable extends Model
{
    /** @use HasFactory<CatalogoContableFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'catalogos_contables';

    protected $guarded = ['id', 'uuid'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'vigente' => 'boolean',
            'es_plantilla' => 'boolean',
        ];
    }

    /**
     * @return HasMany<CuentaContable, $this>
     */
    public function cuentas(): HasMany
    {
        return $this->hasMany(CuentaContable::class, 'catalogo_id');
    }

    public static function vigente(): ?self
    {
        return self::query()->where('vigente', true)->first();
    }

    protected static function newFactory(): CatalogoContableFactory
    {
        return CatalogoContableFactory::new();
    }
}
