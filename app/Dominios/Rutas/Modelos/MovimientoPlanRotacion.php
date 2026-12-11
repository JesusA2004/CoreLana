<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Movimiento de un plan de rotación: la ruta pasa de gestor_saliente a gestor_entrante.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $plan_id
 * @property int $ruta_id
 * @property int|null $gestor_saliente_id
 * @property int|null $gestor_entrante_id
 * @property int|null $orden
 * @property CarbonImmutable|null $ejecutado_en
 */
class MovimientoPlanRotacion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'movimientos_plan_rotacion';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['orden' => 'integer', 'ejecutado_en' => 'datetime'];
    }
}
