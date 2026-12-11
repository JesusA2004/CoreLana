<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Snapshot INMUTABLE de las condiciones aprobadas (trigger corelana_prohibir_modificacion).
 * Créditos crea el crédito desde aquí y recalcula con la fecha real de desembolso.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property int $version_producto_id
 * @property int|null $contrapropuesta_id
 * @property string $instancia_aprobacion
 * @property string $origen_credito
 * @property int $promotor_usuario_id
 * @property int|null $coordinador_usuario_id
 * @property int|null $fuente_fondeo_id
 * @property int|null $grupo_id
 * @property BigDecimal $monto
 * @property BigDecimal $principal
 * @property BigDecimal $desembolso_neto
 * @property int $plazo
 * @property Frecuencia $frecuencia
 * @property int $periodos_gracia
 * @property string $metodo_amortizacion
 * @property string $convencion_dias
 * @property CarbonImmutable $fecha_desembolso_estimada
 * @property CarbonImmutable $fecha_primer_pago_estimada
 * @property BigDecimal $tasa_anual
 * @property string $regla_tasa_id
 * @property string $regla_tasa_descripcion
 * @property BigDecimal $tasa_moratoria_anual
 * @property string $base_moratorio
 * @property BigDecimal $iva_tasa
 * @property bool $iva_sobre_interes
 * @property bool $iva_sobre_moratorios
 * @property BigDecimal|null $cuota_nivelada
 * @property BigDecimal $total_capital
 * @property BigDecimal $total_interes
 * @property BigDecimal $total_iva
 * @property BigDecimal $total_conceptos
 * @property BigDecimal $total_pagos
 * @property BigDecimal $cargos_iniciales
 * @property BigDecimal $iva_cargos_iniciales
 * @property BigDecimal|null $cat
 * @property BigDecimal|null $cat_porcentaje
 * @property string $nota_cat
 * @property int|null $aprobado_por
 * @property CarbonImmutable $aprobado_en
 * @property-read SolicitudCredito $solicitud
 */
class CondicionesAprobadas extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'condiciones_aprobadas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';
        $doce = CastDecimal::class.':12';

        return [
            'monto' => $dos, 'principal' => $dos, 'desembolso_neto' => $dos, 'cuota_nivelada' => $dos,
            'total_capital' => $dos, 'total_interes' => $dos, 'total_iva' => $dos, 'total_conceptos' => $dos,
            'total_pagos' => $dos, 'cargos_iniciales' => $dos, 'iva_cargos_iniciales' => $dos,
            'tasa_anual' => $doce, 'tasa_moratoria_anual' => $doce, 'iva_tasa' => $doce, 'cat' => $doce,
            'cat_porcentaje' => CastDecimal::class.':1',
            'plazo' => 'integer', 'periodos_gracia' => 'integer',
            'frecuencia' => Frecuencia::class,
            'iva_sobre_interes' => 'boolean', 'iva_sobre_moratorios' => 'boolean',
            'fecha_desembolso_estimada' => 'date', 'fecha_primer_pago_estimada' => 'date',
            'aprobado_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<SolicitudCredito, $this> */
    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudCredito::class, 'solicitud_credito_id');
    }

    /** @return HasMany<CuotaPreliminar, $this> */
    public function cuotas(): HasMany
    {
        return $this->hasMany(CuotaPreliminar::class, 'condiciones_aprobadas_id')->orderBy('numero');
    }

    /** @return HasMany<ConceptoCondicionAprobada, $this> */
    public function conceptos(): HasMany
    {
        return $this->hasMany(ConceptoCondicionAprobada::class, 'condiciones_aprobadas_id')->orderBy('id');
    }
}
