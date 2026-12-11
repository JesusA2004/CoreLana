<?php

namespace App\Dominios\Productos\Modelos;

use App\Dominios\Productos\Enums\AplicacionPagoAnticipado;
use App\Dominios\Productos\Enums\LiquidacionIntereses;
use App\Dominios\Productos\Soporte\CastArregloPg;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Políticas no financieras de cálculo de una versión (1:1): pago anticipado, liquidación,
 * límites por cliente, elegibilidad, autorización, renovación y reestructura.
 * Inmutable junto con su versión.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $version_producto_id
 * @property bool $pago_anticipado_permitido
 * @property AplicacionPagoAnticipado $pago_anticipado_aplicacion
 * @property BigDecimal $penalizacion_pago_anticipado
 * @property bool $liquidacion_anticipada_permitida
 * @property LiquidacionIntereses $liquidacion_intereses
 * @property BigDecimal $penalizacion_liquidacion
 * @property int|null $max_creditos_activos
 * @property BigDecimal|null $max_exposicion
 * @property int|null $edad_minima
 * @property int|null $edad_maxima
 * @property int|null $ciclo_minimo
 * @property int|null $antiguedad_minima_meses
 * @property BigDecimal|null $ingreso_minimo_mensual
 * @property list<string>|null $segmentos_permitidos
 * @property BigDecimal|null $monto_requiere_comite
 * @property bool $renovacion_permitida
 * @property BigDecimal|null $renovacion_porcentaje_pagado_minimo
 * @property int|null $renovacion_cuotas_pagadas_minimas
 * @property bool $renovacion_liquidar_con_nuevo
 * @property bool $reestructura_permitida
 * @property int|null $reestructura_maximo
 * @property bool $reestructura_requiere_comite
 */
class PoliticaProducto extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'politicas_producto';

    public const CAMPOS = [
        'pago_anticipado_permitido', 'pago_anticipado_aplicacion', 'penalizacion_pago_anticipado',
        'liquidacion_anticipada_permitida', 'liquidacion_intereses', 'penalizacion_liquidacion',
        'max_creditos_activos', 'max_exposicion', 'edad_minima', 'edad_maxima', 'ciclo_minimo',
        'antiguedad_minima_meses', 'ingreso_minimo_mensual', 'segmentos_permitidos',
        'monto_requiere_comite', 'renovacion_permitida', 'renovacion_porcentaje_pagado_minimo',
        'renovacion_cuotas_pagadas_minimas', 'renovacion_liquidar_con_nuevo',
        'reestructura_permitida', 'reestructura_maximo', 'reestructura_requiere_comite',
    ];

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'pago_anticipado_permitido' => 'boolean',
            'pago_anticipado_aplicacion' => AplicacionPagoAnticipado::class,
            'penalizacion_pago_anticipado' => CastDecimal::class.':12',
            'liquidacion_anticipada_permitida' => 'boolean',
            'liquidacion_intereses' => LiquidacionIntereses::class,
            'penalizacion_liquidacion' => CastDecimal::class.':12',
            'max_creditos_activos' => 'integer',
            'max_exposicion' => CastDecimal::class.':2',
            'edad_minima' => 'integer',
            'edad_maxima' => 'integer',
            'ciclo_minimo' => 'integer',
            'antiguedad_minima_meses' => 'integer',
            'ingreso_minimo_mensual' => CastDecimal::class.':2',
            'segmentos_permitidos' => CastArregloPg::class.':texto',
            'monto_requiere_comite' => CastDecimal::class.':2',
            'renovacion_permitida' => 'boolean',
            'renovacion_porcentaje_pagado_minimo' => CastDecimal::class.':12',
            'renovacion_cuotas_pagadas_minimas' => 'integer',
            'renovacion_liquidar_con_nuevo' => 'boolean',
            'reestructura_permitida' => 'boolean',
            'reestructura_maximo' => 'integer',
            'reestructura_requiere_comite' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<VersionProducto, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionProducto::class, 'version_producto_id');
    }
}
