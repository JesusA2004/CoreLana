<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Parámetros de tesorería de la empresa (una fila por empresa; sin fila = valores por omisión).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $prefijo_referencia
 * @property int $longitud_secuencia_referencia
 * @property BigDecimal|null $umbral_dual_fondeo
 * @property BigDecimal|null $umbral_dual_remesa
 * @property int $tolerancia_dias_conciliacion
 */
class ConfiguracionTesoreria extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'configuraciones_tesoreria';

    protected $guarded = ['id', 'empresa_id'];

    protected $attributes = [
        'prefijo_referencia' => '',
        'longitud_secuencia_referencia' => 8,
        'tolerancia_dias_conciliacion' => 2,
    ];

    protected function casts(): array
    {
        return [
            'longitud_secuencia_referencia' => 'integer',
            'tolerancia_dias_conciliacion' => 'integer',
            'umbral_dual_fondeo' => CastDecimal::class.':2',
            'umbral_dual_remesa' => CastDecimal::class.':2',
        ];
    }

    /** Configuración de la empresa en contexto (no persistida si no existe). */
    public static function actual(): self
    {
        return self::query()->first() ?? new self;
    }
}
