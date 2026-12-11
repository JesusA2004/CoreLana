<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Modelos;

use App\Dominios\Fondeo\Enums\EstadoCuotaPasivo;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Renglón del calendario de amortización del pasivo (generado con el Motor financiero).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $disposicion_fondeo_id
 * @property int $numero
 * @property CarbonImmutable $fecha_inicio
 * @property CarbonImmutable $fecha_vencimiento
 * @property int $dias
 * @property BigDecimal $saldo_inicial
 * @property BigDecimal $capital
 * @property BigDecimal $interes
 * @property BigDecimal $total
 * @property BigDecimal $saldo_final
 * @property BigDecimal $capital_pagado
 * @property BigDecimal $interes_pagado
 * @property EstadoCuotaPasivo $estado
 */
class CuotaPasivoFondeo extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'cuotas_pasivo_fondeo';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoCuotaPasivo::class,
            'fecha_inicio' => 'immutable_date',
            'fecha_vencimiento' => 'immutable_date',
            'numero' => 'integer',
            'dias' => 'integer',
            'saldo_inicial' => CastDecimal::class.':2',
            'capital' => CastDecimal::class.':2',
            'interes' => CastDecimal::class.':2',
            'total' => CastDecimal::class.':2',
            'saldo_final' => CastDecimal::class.':2',
            'capital_pagado' => CastDecimal::class.':2',
            'interes_pagado' => CastDecimal::class.':2',
        ];
    }

    public function capitalPendiente(): BigDecimal
    {
        return $this->capital->minus($this->capital_pagado);
    }

    public function interesPendiente(): BigDecimal
    {
        return $this->interes->minus($this->interes_pagado);
    }
}
