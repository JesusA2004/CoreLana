<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Historial inmutable de transiciones de estado de una sesión de caja.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $sesion_id
 * @property EstadoSesionCaja|null $estado_anterior
 * @property EstadoSesionCaja $estado_nuevo
 * @property int|null $usuario_id
 * @property string|null $motivo
 * @property CarbonImmutable $ocurrido_en
 */
class HistorialSesionCaja extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'historial_sesiones_caja';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'sesion_id' => 'integer',
            'estado_anterior' => EstadoSesionCaja::class,
            'estado_nuevo' => EstadoSesionCaja::class,
            'usuario_id' => 'integer',
            'ocurrido_en' => 'immutable_datetime',
        ];
    }
}
