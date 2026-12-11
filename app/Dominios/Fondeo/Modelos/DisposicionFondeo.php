<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Modelos;

use App\Dominios\Fondeo\Enums\EstadoDisposicion;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Disposición (drawdown) de una línea de fondeo: pasivo con su calendario de amortización.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $linea_fondeo_id
 * @property int $fuente_fondeo_id
 * @property string $folio
 * @property CarbonImmutable $fecha_disposicion
 * @property BigDecimal $monto
 * @property BigDecimal $comision
 * @property BigDecimal $tasa_anual
 * @property MetodoAmortizacion $metodo_amortizacion
 * @property Frecuencia $frecuencia
 * @property int $plazo
 * @property ConvencionDias $convencion_dias
 * @property CarbonImmutable|null $fecha_primer_pago
 * @property BigDecimal $saldo_capital
 * @property BigDecimal $interes_devengado
 * @property BigDecimal $interes_pagado
 * @property CarbonImmutable|null $devengado_hasta
 * @property EstadoDisposicion $estado
 * @property int|null $cuenta_bancaria_id
 * @property string|null $cuenta_contable_banco
 * @property string|null $referencia
 * @property int|null $registrado_por
 * @property CarbonImmutable $registrado_en
 * @property-read LineaFondeo $linea
 * @property-read FuenteFondeo $fuente
 * @property-read Collection<int, CuotaPasivoFondeo> $cuotas
 */
class DisposicionFondeo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'disposiciones_fondeo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoDisposicion::class,
            'metodo_amortizacion' => MetodoAmortizacion::class,
            'frecuencia' => Frecuencia::class,
            'convencion_dias' => ConvencionDias::class,
            'fecha_disposicion' => 'immutable_date',
            'fecha_primer_pago' => 'immutable_date',
            'devengado_hasta' => 'immutable_date',
            'registrado_en' => 'immutable_datetime',
            'monto' => CastDecimal::class.':2',
            'comision' => CastDecimal::class.':2',
            'tasa_anual' => CastDecimal::class.':12',
            'saldo_capital' => CastDecimal::class.':2',
            'interes_devengado' => CastDecimal::class.':2',
            'interes_pagado' => CastDecimal::class.':2',
            'plazo' => 'integer',
        ];
    }

    /** @return BelongsTo<LineaFondeo, $this> */
    public function linea(): BelongsTo
    {
        return $this->belongsTo(LineaFondeo::class, 'linea_fondeo_id');
    }

    /** @return BelongsTo<FuenteFondeo, $this> */
    public function fuente(): BelongsTo
    {
        return $this->belongsTo(FuenteFondeo::class, 'fuente_fondeo_id');
    }

    /** @return HasMany<CuotaPasivoFondeo, $this> */
    public function cuotas(): HasMany
    {
        return $this->hasMany(CuotaPasivoFondeo::class)->orderBy('numero');
    }

    /** Interés devengado aún no pagado (pasivo por intereses). */
    public function interesDevengadoPendiente(): BigDecimal
    {
        $pendiente = $this->interes_devengado->minus($this->interes_pagado);

        return $pendiente->isNegative() ? BigDecimal::zero()->toScale(2) : $pendiente;
    }
}
