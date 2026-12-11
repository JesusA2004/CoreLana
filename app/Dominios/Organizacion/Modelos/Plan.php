<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Plan SaaS (catálogo de plataforma, sin empresa).
 *
 * @property int $id
 * @property string $uuid
 * @property string $clave
 * @property string $nombre
 * @property string|null $descripcion
 * @property BigDecimal $precio_mensual
 * @property string $moneda
 * @property bool $activo
 */
class Plan extends Model
{
    use TieneUuidPublico;

    protected $table = 'planes';

    protected $guarded = ['id', 'uuid'];

    protected function casts(): array
    {
        return ['precio_mensual' => CastDecimal::class.':2', 'activo' => 'boolean'];
    }

    /**
     * @return HasMany<ModuloPlan, $this>
     */
    public function modulos(): HasMany
    {
        return $this->hasMany(ModuloPlan::class);
    }

    /**
     * @return HasMany<LimitePlan, $this>
     */
    public function limites(): HasMany
    {
        return $this->hasMany(LimitePlan::class);
    }
}
