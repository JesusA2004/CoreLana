<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Modelos;

use App\Dominios\Reportes\Enums\TipoCalendarioReporte;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Calendario de periodos de reporte de la empresa (mes natural, mes operativo P01–P13, semanal, quincenal).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property TipoCalendarioReporte $tipo
 * @property int $dia_inicio_semana
 * @property CarbonImmutable|null $fecha_ancla
 * @property int $periodo_semana_extra
 * @property bool $es_principal
 * @property bool $activo
 * @property array<string, string>|null $nombres_periodos
 * @property int|null $creado_por
 */
class CalendarioReporte extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'calendarios_reporte';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoCalendarioReporte::class,
            'dia_inicio_semana' => 'integer',
            'fecha_ancla' => 'immutable_date',
            'periodo_semana_extra' => 'integer',
            'es_principal' => 'boolean',
            'activo' => 'boolean',
            'nombres_periodos' => 'array',
        ];
    }

    /**
     * @return HasMany<PeriodoReporte, $this>
     */
    public function periodos(): HasMany
    {
        return $this->hasMany(PeriodoReporte::class, 'calendario_id');
    }
}
