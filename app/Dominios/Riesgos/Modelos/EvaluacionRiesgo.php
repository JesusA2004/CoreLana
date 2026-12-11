<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Dominios\Riesgos\Enums\ResultadoRiesgo;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Evaluación de riesgo persistida (inmutable).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $persona_id
 * @property int|null $solicitud_credito_id
 * @property int $politica_riesgo_id
 * @property int|null $consulta_buro_id
 * @property ResultadoRiesgo $resultado
 * @property list<array<string, mixed>> $motivos
 * @property array<string, string|null> $variables
 * @property int|null $evaluado_por
 * @property CarbonInterface $evaluado_en
 * @property-read PoliticaRiesgo $politica
 */
class EvaluacionRiesgo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'evaluaciones_riesgo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'resultado' => ResultadoRiesgo::class,
            'motivos' => 'array',
            'variables' => 'array',
            'evaluado_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<PoliticaRiesgo, $this> */
    public function politica(): BelongsTo
    {
        return $this->belongsTo(PoliticaRiesgo::class, 'politica_riesgo_id');
    }
}
