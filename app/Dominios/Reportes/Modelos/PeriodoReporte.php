<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Periodo generado de un calendario (P01-2026: desde/hasta inclusive). Cerrado = inmutable (trigger).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $calendario_id
 * @property int $anio
 * @property int $numero
 * @property string $clave
 * @property string $nombre
 * @property CarbonImmutable $desde
 * @property CarbonImmutable $hasta
 * @property int|null $semanas
 * @property string $estado
 * @property CarbonImmutable|null $cerrado_en
 * @property int|null $cerrado_por
 */
class PeriodoReporte extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'periodos_reporte';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'calendario_id' => 'integer',
            'anio' => 'integer',
            'numero' => 'integer',
            'desde' => 'immutable_date',
            'hasta' => 'immutable_date',
            'semanas' => 'integer',
            'cerrado_en' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<CalendarioReporte, $this>
     */
    public function calendario(): BelongsTo
    {
        return $this->belongsTo(CalendarioReporte::class, 'calendario_id');
    }

    /**
     * @return array{clave: string, nombre: string, anio: int, numero: int, desde: string, hasta: string, dias: int, semanas: int|null, estado: string}
     */
    public function aArreglo(): array
    {
        return [
            'clave' => $this->clave, 'nombre' => $this->nombre, 'anio' => $this->anio, 'numero' => $this->numero,
            'desde' => $this->desde->toDateString(), 'hasta' => $this->hasta->toDateString(),
            'dias' => (int) $this->desde->diffInDays($this->hasta) + 1, 'semanas' => $this->semanas, 'estado' => $this->estado,
        ];
    }
}
