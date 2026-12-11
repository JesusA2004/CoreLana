<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Contrapropuesta re-simulada con la versión de producto de la solicitud.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property int $propuesta_por
 * @property BigDecimal $monto
 * @property int $plazo
 * @property Frecuencia $frecuencia
 * @property int $periodos_gracia
 * @property CarbonImmutable $fecha_desembolso_estimada
 * @property CarbonImmutable|null $fecha_primer_pago_estimada
 * @property BigDecimal $tasa_anual
 * @property string $regla_tasa_id
 * @property BigDecimal $cuota_periodica
 * @property BigDecimal $total_pagos
 * @property BigDecimal|null $cat_porcentaje
 * @property string $motivo
 * @property string $estado
 * @property CarbonImmutable|null $respondida_en
 * @property int|null $respuesta_registrada_por
 */
class Contrapropuesta extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'contrapropuestas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'monto' => CastDecimal::class.':2',
            'plazo' => 'integer',
            'periodos_gracia' => 'integer',
            'frecuencia' => Frecuencia::class,
            'fecha_desembolso_estimada' => 'date',
            'fecha_primer_pago_estimada' => 'date',
            'tasa_anual' => CastDecimal::class.':12',
            'cuota_periodica' => CastDecimal::class.':2',
            'total_pagos' => CastDecimal::class.':2',
            'cat_porcentaje' => CastDecimal::class.':1',
            'respondida_en' => 'datetime',
        ];
    }
}
