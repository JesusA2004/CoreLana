<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Aprobación inmutable (persona facultada o resolución de comité).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property int $ronda_aprobacion
 * @property string $instancia
 * @property int|null $nivel
 * @property int|null $aprobador_usuario_id
 * @property int|null $sesion_comite_id
 * @property BigDecimal $monto
 * @property string|null $comentario
 * @property CarbonImmutable $aprobado_en
 */
class AprobacionCredito extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'aprobaciones_credito';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['monto' => CastDecimal::class.':2', 'nivel' => 'integer', 'ronda_aprobacion' => 'integer', 'aprobado_en' => 'datetime'];
    }
}
