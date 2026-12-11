<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Transición de estado de una solicitud de reestructura (INMUTABLE).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $solicitud_reestructura_id
 * @property string|null $estado_anterior
 * @property string $estado_nuevo
 * @property string|null $motivo
 * @property int|null $usuario_id
 * @property CarbonImmutable $ocurrido_en
 */
class HistorialEstadoReestructura extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'historial_estado_reestructura';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['ocurrido_en' => 'immutable_datetime'];
    }
}
