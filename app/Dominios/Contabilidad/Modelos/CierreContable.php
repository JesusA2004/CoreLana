<?php

namespace App\Dominios\Contabilidad\Modelos;

use App\Dominios\Contabilidad\Enums\AccionPeriodo;
use App\Dominios\Contabilidad\Enums\EstadoPeriodo;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Historial inmutable de transiciones de periodos contables.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $periodo_id
 * @property AccionPeriodo $accion
 * @property EstadoPeriodo|null $estado_anterior
 * @property EstadoPeriodo $estado_nuevo
 * @property int|null $usuario_id
 * @property int|null $autorizado_por
 * @property string|null $motivo
 * @property array<string, mixed>|null $totales
 * @property CarbonImmutable $creado_en
 */
class CierreContable extends Model
{
    use PerteneceAEmpresa;

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = null;

    protected $table = 'cierres_contables';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'accion' => AccionPeriodo::class,
            'estado_anterior' => EstadoPeriodo::class,
            'estado_nuevo' => EstadoPeriodo::class,
            'totales' => 'array',
            'creado_en' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<PeriodoContable, $this>
     */
    public function periodo(): BelongsTo
    {
        return $this->belongsTo(PeriodoContable::class, 'periodo_id');
    }
}
