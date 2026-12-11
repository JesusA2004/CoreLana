<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Historial inmutable de estados (quién, cuándo, por qué). Base de los reportes de SLA.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property EstadoSolicitud|null $estado_anterior
 * @property EstadoSolicitud $estado_nuevo
 * @property int|null $usuario_id
 * @property string|null $motivo
 * @property array<string, mixed>|null $metadatos
 * @property CarbonImmutable $ocurrido_en
 */
class HistorialEstadoSolicitud extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'historial_estado_solicitud';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado_anterior' => EstadoSolicitud::class,
            'estado_nuevo' => EstadoSolicitud::class,
            'metadatos' => 'array',
            'ocurrido_en' => 'datetime',
        ];
    }
}
