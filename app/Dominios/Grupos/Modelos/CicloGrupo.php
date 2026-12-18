<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Modelos;

use App\Dominios\Grupos\Enums\EstadoCiclo;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ciclo del grupo (un crédito grupal o un conjunto de créditos individuales simultáneos).
 * `credito_grupal_id` con FK compuesta por empresa a `creditos`; `solicitud_credito_id` sin FK (Originación).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $grupo_solidario_id
 * @property int $numero
 * @property CarbonImmutable $fecha_inicio
 * @property CarbonImmutable|null $fecha_fin
 * @property EstadoCiclo $estado
 * @property int|null $producto_crediticio_id
 * @property int|null $solicitud_credito_id
 * @property int|null $credito_grupal_id
 * @property int $integrantes_al_inicio
 * @property string|null $motivo_cierre
 * @property int|null $abierto_por
 * @property int|null $cerrado_por
 * @property-read GrupoSolidario $grupo
 * @property-read Collection<int, ParticipacionCiclo> $participaciones
 */
class CicloGrupo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'ciclos_grupo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoCiclo::class,
            'fecha_inicio' => 'immutable_date',
            'fecha_fin' => 'immutable_date',
            'numero' => 'integer',
            'integrantes_al_inicio' => 'integer',
        ];
    }

    /** @return BelongsTo<GrupoSolidario, $this> */
    public function grupo(): BelongsTo
    {
        return $this->belongsTo(GrupoSolidario::class, 'grupo_solidario_id');
    }

    /** @return HasMany<ParticipacionCiclo, $this> */
    public function participaciones(): HasMany
    {
        return $this->hasMany(ParticipacionCiclo::class);
    }
}
