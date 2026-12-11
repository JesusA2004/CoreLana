<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Devengo de interés del pasivo por un rango de días. INMUTABLE.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $disposicion_fondeo_id
 * @property CarbonImmutable $fecha_desde
 * @property CarbonImmutable $fecha_hasta
 * @property int $dias
 * @property BigDecimal $saldo_base
 * @property BigDecimal $tasa_anual
 * @property BigDecimal $monto
 */
class DevengoInteresPasivo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'devengos_interes_pasivo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'fecha_desde' => 'immutable_date',
            'fecha_hasta' => 'immutable_date',
            'registrado_en' => 'immutable_datetime',
            'dias' => 'integer',
            'saldo_base' => CastDecimal::class.':2',
            'tasa_anual' => CastDecimal::class.':12',
            'monto' => CastDecimal::class.':2',
        ];
    }
}
