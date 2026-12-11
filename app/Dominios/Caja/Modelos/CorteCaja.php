<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\TipoCorte;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Corte de caja (parcial o final): foto inmutable de los totales por medio y tipo.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $sesion_id
 * @property int $caja_id
 * @property TipoCorte $tipo
 * @property int $numero
 * @property int|null $arqueo_id
 * @property array<string, mixed> $totales
 * @property BigDecimal $efectivo_esperado
 * @property BigDecimal|null $efectivo_contado
 * @property BigDecimal|null $diferencia
 * @property int $movimientos_incluidos
 * @property int|null $ultimo_movimiento_id
 * @property int $registrado_por
 * @property CarbonImmutable $registrado_en
 * @property-read ArqueoCaja|null $arqueo
 */
class CorteCaja extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'cortes_caja';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'sesion_id' => 'integer',
            'caja_id' => 'integer',
            'tipo' => TipoCorte::class,
            'numero' => 'integer',
            'arqueo_id' => 'integer',
            'totales' => 'array',
            'efectivo_esperado' => CastDecimal::class.':2',
            'efectivo_contado' => CastDecimal::class.':2',
            'diferencia' => CastDecimal::class.':2',
            'movimientos_incluidos' => 'integer',
            'ultimo_movimiento_id' => 'integer',
            'registrado_por' => 'integer',
            'registrado_en' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<ArqueoCaja, $this>
     */
    public function arqueo(): BelongsTo
    {
        return $this->belongsTo(ArqueoCaja::class, 'arqueo_id');
    }
}
