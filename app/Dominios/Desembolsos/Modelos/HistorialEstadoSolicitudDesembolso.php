<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Historial inmutable de la solicitud: transiciones, rechazos por bloqueo, observaciones y autorizaciones parciales.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $solicitud_desembolso_id
 * @property string $evento
 * @property string|null $estado_anterior
 * @property string $estado_nuevo
 * @property string|null $motivo
 * @property array<string, mixed>|null $datos
 * @property int|null $usuario_id
 * @property CarbonImmutable $created_at
 */
class HistorialEstadoSolicitudDesembolso extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'historial_estado_solicitud_desembolso';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'solicitud_desembolso_id' => 'integer',
            'usuario_id' => 'integer',
            'datos' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
