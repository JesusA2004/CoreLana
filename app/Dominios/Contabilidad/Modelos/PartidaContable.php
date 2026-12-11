<?php

namespace App\Dominios\Contabilidad\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Partida (renglón) de una póliza. Exactamente uno de cargo/abono es > 0 (CHECK).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $poliza_id
 * @property int $numero_linea
 * @property int $cuenta_id
 * @property CarbonImmutable $fecha_contable
 * @property BigDecimal $cargo
 * @property BigDecimal $abono
 * @property string $moneda
 * @property BigDecimal $tipo_cambio
 * @property BigDecimal $importe_moneda_base
 * @property string|null $tercero_tipo
 * @property int|null $tercero_id
 * @property string|null $tercero_uuid
 * @property int|null $sucursal_id
 * @property int|null $nodo_id
 * @property int|null $producto_id
 * @property int|null $centro_costo_id
 * @property string|null $descripcion
 * @property CarbonImmutable|null $created_at
 */
class PartidaContable extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'partidas_contables';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'numero_linea' => 'integer',
            'fecha_contable' => 'immutable_date',
            'cargo' => CastDecimal::class.':2',
            'abono' => CastDecimal::class.':2',
            'tipo_cambio' => CastDecimal::class.':10',
            'importe_moneda_base' => CastDecimal::class.':2',
            'tercero_id' => 'integer',
            'sucursal_id' => 'integer',
            'nodo_id' => 'integer',
            'producto_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Poliza, $this>
     */
    public function poliza(): BelongsTo
    {
        return $this->belongsTo(Poliza::class, 'poliza_id');
    }

    /**
     * @return BelongsTo<CuentaContable, $this>
     */
    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_id');
    }

    /**
     * @return BelongsTo<CentroCosto, $this>
     */
    public function centroCosto(): BelongsTo
    {
        return $this->belongsTo(CentroCosto::class, 'centro_costo_id');
    }
}
