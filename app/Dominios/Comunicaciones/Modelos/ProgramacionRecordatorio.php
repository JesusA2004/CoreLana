<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Modelos;

use App\Dominios\Comunicaciones\Enums\Periodicidad;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $nombre
 * @property bool $activa
 * @property string $plantilla_clave
 * @property list<string> $canales
 * @property array<string, mixed> $audiencia
 * @property Periodicidad $periodicidad
 * @property string $hora
 * @property int|null $dia_semana
 * @property int|null $dia_mes
 * @property string $ventana_inicio
 * @property string $ventana_fin
 * @property int $limite_por_cliente_dia
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property CarbonImmutable|null $pausada_en
 * @property CarbonImmutable|null $ultima_ejecucion_en
 * @property int|null $creada_por
 * @property int|null $actualizada_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ProgramacionRecordatorio extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'programaciones_recordatorio';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'activa' => 'boolean',
            'canales' => 'array',
            'audiencia' => 'array',
            'periodicidad' => Periodicidad::class,
            'dia_semana' => 'integer',
            'dia_mes' => 'integer',
            'limite_por_cliente_dia' => 'integer',
            'vigente_desde' => 'date',
            'vigente_hasta' => 'date',
            'pausada_en' => 'datetime',
            'ultima_ejecucion_en' => 'datetime',
        ];
    }

    /** @return HasMany<EjecucionRecordatorio, $this> */
    public function ejecuciones(): HasMany
    {
        return $this->hasMany(EjecucionRecordatorio::class, 'programacion_id');
    }
}
