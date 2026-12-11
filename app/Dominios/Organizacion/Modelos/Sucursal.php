<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Models\User;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Database\Factories\SucursalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $region_id
 * @property int|null $zona_id
 * @property string $codigo
 * @property string|null $prefijo_contrato
 * @property string $nombre
 * @property string|null $calle
 * @property string|null $numero_exterior
 * @property string|null $numero_interior
 * @property string|null $colonia
 * @property string|null $municipio
 * @property string|null $estado_geografico
 * @property string|null $codigo_postal
 * @property string $pais
 * @property string|null $telefono
 * @property int|null $responsable_usuario_id
 * @property string|null $zona_horaria
 * @property BigDecimal|null $limite_efectivo
 * @property BigDecimal|null $limite_desembolso_diario
 * @property EstadoUnidad $estado
 * @property float|null $latitud
 * @property float|null $longitud
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $responsable
 * @property-read Region|null $region
 * @property-read Zona|null $zona
 */
class Sucursal extends Model
{
    /** @use HasFactory<SucursalFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUbicacionGeografica, TieneUuidPublico;

    protected $table = 'sucursales';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'latitud', 'longitud'];

    protected $hidden = ['ubicacion'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoUnidad::class,
            'limite_efectivo' => CastDecimal::class.':2',
            'limite_desembolso_diario' => CastDecimal::class.':2',
            'latitud' => 'float',
            'longitud' => 'float',
        ];
    }

    /**
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * @return BelongsTo<Zona, $this>
     */
    public function zona(): BelongsTo
    {
        return $this->belongsTo(Zona::class);
    }

    /**
     * @return HasMany<NodoOperativo, $this>
     */
    public function nodos(): HasMany
    {
        return $this->hasMany(NodoOperativo::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_usuario_id');
    }

    protected static function newFactory(): SucursalFactory
    {
        return SucursalFactory::new();
    }
}
