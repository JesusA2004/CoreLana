<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Dominios\Rutas\Enums\EstadoPlanRotacion;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Plan de rotación de gestores titulares entre rutas.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property EstadoPlanRotacion $estado
 * @property CarbonImmutable $fecha_efectiva
 * @property string $motivo
 * @property bool $permite_sin_asignar
 * @property array<string, mixed>|null $resultado_validacion
 * @property int $total
 * @property int $procesados
 * @property string|null $error
 * @property int $creado_por
 * @property int|null $validado_por
 * @property CarbonImmutable|null $validado_en
 * @property int|null $autorizado_por
 * @property CarbonImmutable|null $autorizado_en
 * @property int|null $ejecutado_por
 * @property CarbonImmutable|null $ejecucion_iniciada_en
 * @property CarbonImmutable|null $ejecutado_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, MovimientoPlanRotacion> $movimientos
 */
class PlanRotacionRuta extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'planes_rotacion_ruta';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoPlanRotacion::class,
            'fecha_efectiva' => 'datetime',
            'permite_sin_asignar' => 'boolean',
            'resultado_validacion' => 'array',
            'total' => 'integer',
            'procesados' => 'integer',
            'validado_en' => 'datetime',
            'autorizado_en' => 'datetime',
            'ejecucion_iniciada_en' => 'datetime',
            'ejecutado_en' => 'datetime',
        ];
    }

    /** @return HasMany<MovimientoPlanRotacion, $this> */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoPlanRotacion::class, 'plan_id');
    }
}
