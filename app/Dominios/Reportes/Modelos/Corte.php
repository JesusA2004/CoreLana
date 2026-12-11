<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Modelos;

use App\Dominios\Reportes\Enums\EstadoCorte;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Corte (ADR 0005). Cerrado = inmutable (trigger reportes_cortes_validar); nunca se reabre.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property TipoCorte $tipo
 * @property int $secuencia
 * @property CarbonImmutable $fecha_corte
 * @property CarbonImmutable|null $desde
 * @property int|null $calendario_id
 * @property int|null $periodo_id
 * @property EstadoCorte $estado
 * @property CarbonImmutable $abierto_en
 * @property CarbonImmutable|null $cerrado_en
 * @property CarbonImmutable|null $finalizado_en
 * @property int|null $cerrado_por
 * @property int|null $corte_corrige_id
 * @property array<string, int>|null $versiones_kpi
 * @property array<string, mixed>|null $resumen
 * @property string|null $observaciones
 */
class Corte extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'cortes';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoCorte::class,
            'estado' => EstadoCorte::class,
            'secuencia' => 'integer',
            'fecha_corte' => 'immutable_date',
            'desde' => 'immutable_date',
            'calendario_id' => 'integer',
            'periodo_id' => 'integer',
            'abierto_en' => 'immutable_datetime',
            'cerrado_en' => 'immutable_datetime',
            'finalizado_en' => 'immutable_datetime',
            'cerrado_por' => 'integer',
            'corte_corrige_id' => 'integer',
            'versiones_kpi' => 'array',
            'resumen' => 'array',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'uuid' => $this->uuid,
            'tipo' => $this->tipo->value,
            'secuencia' => $this->secuencia,
            'fecha_corte' => $this->fecha_corte->toDateString(),
            'desde' => $this->desde?->toDateString(),
            'estado' => $this->estado->value,
            'abierto_en' => $this->abierto_en->toIso8601String(),
            'cerrado_en' => $this->cerrado_en?->toIso8601String(),
            'finalizado_en' => $this->finalizado_en?->toIso8601String(),
            'versiones_kpi' => $this->versiones_kpi,
            'resumen' => $this->resumen,
            'observaciones' => $this->observaciones,
        ];
    }
}
