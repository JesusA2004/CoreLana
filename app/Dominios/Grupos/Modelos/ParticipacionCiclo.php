<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Integrante que participa en un ciclo (instantánea al iniciarlo) y su crédito individual (FK compuesta por empresa a `creditos`).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $ciclo_grupo_id
 * @property int $integrante_grupo_id
 * @property string $cargo
 * @property int|null $credito_id
 * @property BigDecimal|null $monto_solicitado
 * @property-read IntegranteGrupo $integrante
 */
class ParticipacionCiclo extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'participaciones_ciclo';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['monto_solicitado' => CastDecimal::class.':2'];
    }

    /** @return BelongsTo<IntegranteGrupo, $this> */
    public function integrante(): BelongsTo
    {
        return $this->belongsTo(IntegranteGrupo::class, 'integrante_grupo_id');
    }
}
