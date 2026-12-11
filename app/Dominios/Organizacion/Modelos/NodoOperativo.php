<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Dominios\Organizacion\Enums\EstadoOperativoNodo;
use App\Models\User;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Database\Factories\NodoOperativoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Punto operativo bajo una sucursal (fijo, móvil, ruta, módulo...). Las cajas cuelgan de aquí.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $sucursal_id
 * @property int $tipo_nodo_id
 * @property string $codigo
 * @property string $nombre
 * @property int|null $responsable_usuario_id
 * @property BigDecimal|null $limite_efectivo
 * @property EstadoOperativoNodo $estado_operativo
 * @property float|null $latitud
 * @property float|null $longitud
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $responsable
 * @property-read Sucursal $sucursal
 * @property-read TipoNodo $tipoNodo
 */
class NodoOperativo extends Model
{
    /** @use HasFactory<NodoOperativoFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUbicacionGeografica, TieneUuidPublico;

    protected $table = 'nodos_operativos';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'latitud', 'longitud'];

    protected $hidden = ['ubicacion', 'cobertura'];

    protected function casts(): array
    {
        return [
            'estado_operativo' => EstadoOperativoNodo::class,
            'limite_efectivo' => CastDecimal::class.':2',
            'latitud' => 'float',
            'longitud' => 'float',
        ];
    }

    /**
     * @return BelongsTo<Sucursal, $this>
     */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /**
     * @return BelongsTo<TipoNodo, $this>
     */
    public function tipoNodo(): BelongsTo
    {
        return $this->belongsTo(TipoNodo::class);
    }

    /**
     * @return HasMany<HistorialAsignacionNodo, $this>
     */
    public function historial(): HasMany
    {
        return $this->hasMany(HistorialAsignacionNodo::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_usuario_id');
    }

    protected static function newFactory(): NodoOperativoFactory
    {
        return NodoOperativoFactory::new();
    }
}
