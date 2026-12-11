<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Dictamen del analista (inmutable).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property int $analista_usuario_id
 * @property int $evaluacion_crediticia_id
 * @property string $recomendacion
 * @property BigDecimal|null $monto_propuesto
 * @property int|null $plazo_propuesto
 * @property Frecuencia|null $frecuencia_propuesta
 * @property string|null $condiciones_propuestas
 * @property string $justificacion
 * @property CarbonImmutable $dictaminado_en
 */
class Dictamen extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'dictamenes';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'monto_propuesto' => CastDecimal::class.':2',
            'plazo_propuesto' => 'integer',
            'frecuencia_propuesta' => Frecuencia::class,
            'dictaminado_en' => 'datetime',
        ];
    }
}
