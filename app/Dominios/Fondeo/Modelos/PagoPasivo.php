<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pago al fondeador. INMUTABLE (trigger corelana_prohibir_modificacion).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $disposicion_fondeo_id
 * @property int $linea_fondeo_id
 * @property int $fuente_fondeo_id
 * @property string $folio
 * @property CarbonImmutable $fecha_pago
 * @property BigDecimal $monto_total
 * @property BigDecimal $capital
 * @property BigDecimal $interes
 * @property BigDecimal $interes_devengado_aplicado
 * @property BigDecimal $comision
 * @property int|null $cuenta_bancaria_id
 * @property string|null $cuenta_contable_banco
 * @property string|null $referencia
 * @property int|null $registrado_por
 * @property CarbonImmutable $registrado_en
 * @property-read DisposicionFondeo $disposicion
 */
class PagoPasivo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'pagos_pasivo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'fecha_pago' => 'immutable_date',
            'registrado_en' => 'immutable_datetime',
            'monto_total' => CastDecimal::class.':2',
            'capital' => CastDecimal::class.':2',
            'interes' => CastDecimal::class.':2',
            'interes_devengado_aplicado' => CastDecimal::class.':2',
            'comision' => CastDecimal::class.':2',
        ];
    }

    /** @return BelongsTo<DisposicionFondeo, $this> */
    public function disposicion(): BelongsTo
    {
        return $this->belongsTo(DisposicionFondeo::class, 'disposicion_fondeo_id');
    }
}
