<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Historial inmutable de transiciones de fondeos y remesas.
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $traslado_tipo
 * @property int $traslado_id
 * @property string|null $estado_anterior
 * @property string $estado_nuevo
 * @property string $accion
 * @property int|null $usuario_id
 * @property string|null $motivo
 * @property array<string, mixed>|null $metadatos
 * @property CarbonImmutable $ocurrido_en
 */
class HistorialTraslado extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'historial_traslados_tesoreria';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'metadatos' => 'array',
            'ocurrido_en' => 'immutable_datetime',
        ];
    }
}
