<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Originacion\Enums\TipoExcepcion;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Excepción de política autorizada (inmutable): permiso explícito + justificación + auditoría.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property int $ronda_aprobacion
 * @property TipoExcepcion $tipo
 * @property string $incumplimiento
 * @property string $justificacion
 * @property int $autorizada_por
 * @property CarbonImmutable $autorizada_en
 */
class ExcepcionPolitica extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'excepciones_politica';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['tipo' => TipoExcepcion::class, 'ronda_aprobacion' => 'integer', 'autorizada_en' => 'datetime'];
    }
}
