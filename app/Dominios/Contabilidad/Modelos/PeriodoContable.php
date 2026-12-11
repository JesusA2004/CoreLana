<?php

namespace App\Dominios\Contabilidad\Modelos;

use App\Dominios\Contabilidad\Enums\EstadoPeriodo;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Database\Factories\Contabilidad\PeriodoContableFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Periodo contable mensual por empresa.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $anio
 * @property int $mes
 * @property CarbonImmutable $fecha_inicio
 * @property CarbonImmutable $fecha_fin
 * @property EstadoPeriodo $estado
 * @property CarbonImmutable|null $bloqueado_en
 * @property int|null $cerrado_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PeriodoContable extends Model
{
    /** @use HasFactory<PeriodoContableFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'periodos_contables';

    protected $guarded = ['id', 'uuid'];

    protected function casts(): array
    {
        return [
            'anio' => 'integer',
            'mes' => 'integer',
            'fecha_inicio' => 'immutable_date',
            'fecha_fin' => 'immutable_date',
            'estado' => EstadoPeriodo::class,
            'bloqueado_en' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<Poliza, $this>
     */
    public function polizas(): HasMany
    {
        return $this->hasMany(Poliza::class, 'periodo_id');
    }

    public function etiqueta(): string
    {
        return sprintf('%04d-%02d', $this->anio, $this->mes);
    }

    protected static function newFactory(): PeriodoContableFactory
    {
        return PeriodoContableFactory::new();
    }
}
