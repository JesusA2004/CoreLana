<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\TipoArqueo;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Conteo físico de efectivo por denominación (apertura, parcial, corte parcial o cierre). Inmutable.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $sesion_id
 * @property TipoArqueo $tipo
 * @property BigDecimal $efectivo_esperado
 * @property BigDecimal $efectivo_contado
 * @property BigDecimal $diferencia
 * @property int $contado_por
 * @property int|null $supervisor_id
 * @property int|null $ultimo_movimiento_id
 * @property string|null $observaciones
 * @property CarbonImmutable $registrado_en
 * @property-read SesionCaja $sesion
 */
class ArqueoCaja extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'arqueos_caja';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'sesion_id' => 'integer',
            'tipo' => TipoArqueo::class,
            'efectivo_esperado' => CastDecimal::class.':2',
            'efectivo_contado' => CastDecimal::class.':2',
            'diferencia' => CastDecimal::class.':2',
            'contado_por' => 'integer',
            'supervisor_id' => 'integer',
            'ultimo_movimiento_id' => 'integer',
            'registrado_en' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<SesionCaja, $this>
     */
    public function sesion(): BelongsTo
    {
        return $this->belongsTo(SesionCaja::class, 'sesion_id');
    }

    /**
     * @return HasMany<ArqueoDenominacion, $this>
     */
    public function detalle(): HasMany
    {
        return $this->hasMany(ArqueoDenominacion::class, 'arqueo_id')->orderBy('id');
    }
}
