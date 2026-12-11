<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Modelos;

use App\Dominios\Comunicaciones\Enums\EstadoEjecucion;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bitácora de corridas de una programación (una por ocurrencia; las pruebas no cuentan).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $programacion_id
 * @property CarbonImmutable $programada_para
 * @property bool $es_prueba
 * @property EstadoEjecucion $estado
 * @property CarbonImmutable $iniciada_en
 * @property CarbonImmutable|null $finalizada_en
 * @property int $candidatos
 * @property int $encoladas
 * @property int $duplicadas
 * @property int $omitidas_filtro
 * @property int $omitidas_limite
 * @property int $omitidas_consentimiento
 * @property int $errores
 * @property string|null $detalle
 * @property int|null $solicitada_por
 */
class EjecucionRecordatorio extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'ejecuciones_recordatorio';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'programada_para' => 'datetime',
            'es_prueba' => 'boolean',
            'estado' => EstadoEjecucion::class,
            'iniciada_en' => 'datetime',
            'finalizada_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<ProgramacionRecordatorio, $this> */
    public function programacion(): BelongsTo
    {
        return $this->belongsTo(ProgramacionRecordatorio::class, 'programacion_id');
    }
}
