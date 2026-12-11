<?php

namespace App\Dominios\Productos\Modelos;

use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Enums\TipoProducto;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Database\Factories\ProductoCrediticioFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Producto crediticio (agregado raíz de la configuración). La configuración financiera
 * vive en sus versiones; el producto solo guarda identidad, tipo, estado y la versión vigente.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property string|null $descripcion
 * @property TipoProducto $tipo
 * @property bool $con_garantia
 * @property bool $requiere_autorizacion_dual
 * @property EstadoProducto $estado
 * @property int|null $version_vigente_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read VersionProducto|null $versionVigente
 */
class ProductoCrediticio extends Model
{
    /** @use HasFactory<ProductoCrediticioFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'productos_crediticios';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'estado', 'version_vigente_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoProducto::class,
            'estado' => EstadoProducto::class,
            'con_garantia' => 'boolean',
            'requiere_autorizacion_dual' => 'boolean',
        ];
    }

    /**
     * @return HasMany<VersionProducto, $this>
     */
    public function versiones(): HasMany
    {
        return $this->hasMany(VersionProducto::class, 'producto_crediticio_id');
    }

    /**
     * @return BelongsTo<VersionProducto, $this>
     */
    public function versionVigente(): BelongsTo
    {
        return $this->belongsTo(VersionProducto::class, 'version_vigente_id');
    }

    protected static function newFactory(): ProductoCrediticioFactory
    {
        return ProductoCrediticioFactory::new();
    }
}
