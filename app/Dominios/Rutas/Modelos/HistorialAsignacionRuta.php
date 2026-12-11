<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Quién cubrió una ruta y cuándo (un renglón vigente por rol; cada cambio cierra el anterior).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $ruta_id
 * @property int $usuario_id
 * @property RolAsignacionRuta $rol
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property string|null $motivo
 * @property int|null $registrado_por
 * @property int|null $cobertura_id
 * @property int|null $plan_rotacion_id
 */
class HistorialAsignacionRuta extends Model
{
    use PerteneceAEmpresa;

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = null;

    protected $table = 'historial_asignaciones_ruta';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'rol' => RolAsignacionRuta::class,
            'vigente_desde' => 'datetime',
            'vigente_hasta' => 'datetime',
        ];
    }
}
