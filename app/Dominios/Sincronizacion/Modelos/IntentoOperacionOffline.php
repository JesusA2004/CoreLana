<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Rastro inmutable de cada intento de aplicación, revisión o resolución de una operación offline.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $operacion_offline_id
 * @property int $numero
 * @property string $resultado
 * @property string $estado_anterior
 * @property string $estado_nuevo
 * @property array<string, mixed> $detalle
 * @property int|null $actor_id
 * @property CarbonImmutable $ocurrido_en
 */
class IntentoOperacionOffline extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'intentos_operacion_offline';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'detalle' => 'array',
            'ocurrido_en' => 'datetime',
        ];
    }
}
