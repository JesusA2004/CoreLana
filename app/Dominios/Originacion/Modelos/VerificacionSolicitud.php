<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Originacion\Enums\MomentoVerificacion;
use App\Dominios\Originacion\Enums\ResultadoVerificacion;
use App\Dominios\Originacion\Enums\TipoVerificacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Resultado inmutable de una verificación (bloqueos, conflictos, elegibilidad, exposición...).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int|null $solicitud_credito_id
 * @property int $cliente_id
 * @property int $persona_id
 * @property TipoVerificacion $tipo
 * @property MomentoVerificacion $momento
 * @property ResultadoVerificacion $resultado
 * @property array<string, mixed>|null $detalle
 * @property int|null $usuario_id
 * @property CarbonImmutable $verificado_en
 */
class VerificacionSolicitud extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'verificaciones_solicitud';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoVerificacion::class,
            'momento' => MomentoVerificacion::class,
            'resultado' => ResultadoVerificacion::class,
            'detalle' => 'array',
            'verificado_en' => 'datetime',
        ];
    }
}
