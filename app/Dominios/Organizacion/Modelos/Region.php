<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Database\Factories\RegionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property int|null $responsable_usuario_id
 * @property EstadoUnidad $estado
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $responsable
 */
class Region extends Model
{
    /** @use HasFactory<RegionFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'regiones';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['estado' => EstadoUnidad::class];
    }

    /**
     * @return HasMany<Zona, $this>
     */
    public function zonas(): HasMany
    {
        return $this->hasMany(Zona::class);
    }

    /**
     * @return HasMany<Sucursal, $this>
     */
    public function sucursales(): HasMany
    {
        return $this->hasMany(Sucursal::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_usuario_id');
    }

    protected static function newFactory(): RegionFactory
    {
        return RegionFactory::new();
    }
}
