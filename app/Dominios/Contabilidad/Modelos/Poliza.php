<?php

namespace App\Dominios\Contabilidad\Modelos;

use App\Dominios\Contabilidad\Enums\EstadoPoliza;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Póliza contable (asiento). Contabilizada = inmutable (triggers polizas_proteger y
 * polizas_cuadre). Se corrige únicamente con una póliza de reverso.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string|null $folio
 * @property TipoPoliza $tipo
 * @property CarbonImmutable $fecha_contable
 * @property int $periodo_id
 * @property EstadoPoliza $estado
 * @property string $moneda
 * @property BigDecimal $tipo_cambio
 * @property string $concepto
 * @property string|null $evento_tipo
 * @property string|null $evento_uuid
 * @property string|null $hash_evento
 * @property int|null $regla_id
 * @property int|null $poliza_reversada_id
 * @property string|null $motivo_reverso
 * @property int|null $autorizado_por
 * @property int|null $creada_por
 * @property int|null $contabilizada_por
 * @property CarbonImmutable|null $contabilizada_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Poliza extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'polizas';

    protected $guarded = ['id', 'uuid'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoPoliza::class,
            'estado' => EstadoPoliza::class,
            'fecha_contable' => 'immutable_date',
            'tipo_cambio' => CastDecimal::class.':10',
            'contabilizada_en' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<PartidaContable, $this>
     */
    public function partidas(): HasMany
    {
        return $this->hasMany(PartidaContable::class, 'poliza_id')->orderBy('numero_linea');
    }

    /**
     * @return BelongsTo<PeriodoContable, $this>
     */
    public function periodo(): BelongsTo
    {
        return $this->belongsTo(PeriodoContable::class, 'periodo_id');
    }

    /**
     * Póliza original que esta póliza revierte.
     *
     * @return BelongsTo<Poliza, $this>
     */
    public function polizaReversada(): BelongsTo
    {
        return $this->belongsTo(self::class, 'poliza_reversada_id');
    }

    /**
     * Póliza de reverso que anula a esta (si existe).
     *
     * @return HasOne<Poliza, $this>
     */
    public function reverso(): HasOne
    {
        return $this->hasOne(self::class, 'poliza_reversada_id');
    }

    /**
     * @return BelongsTo<ReglaContabilizacion, $this>
     */
    public function regla(): BelongsTo
    {
        return $this->belongsTo(ReglaContabilizacion::class, 'regla_id');
    }

    public function estaContabilizada(): bool
    {
        return $this->estado === EstadoPoliza::Contabilizada;
    }
}
