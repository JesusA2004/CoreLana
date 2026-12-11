<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\RolAsignacionCaja;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Encargado o suplente de una caja con vigencia. Historial: nunca se sobrescribe ni se borra,
 * solo se cierra la vigencia (trigger caja_validar_asignacion).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $caja_id
 * @property int $usuario_id
 * @property RolAsignacionCaja $rol
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property int $asignado_por
 * @property string|null $motivo
 * @property int|null $finalizado_por
 * @property string|null $motivo_fin
 * @property-read Caja $caja
 * @property-read User $usuario
 */
class AsignacionCaja extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'asignaciones_caja';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'caja_id' => 'integer',
            'usuario_id' => 'integer',
            'rol' => RolAsignacionCaja::class,
            'vigente_desde' => 'immutable_datetime',
            'vigente_hasta' => 'immutable_datetime',
            'asignado_por' => 'integer',
            'finalizado_por' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Caja, $this>
     */
    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
