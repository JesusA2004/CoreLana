<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Modelos;

use App\Dominios\Seguridad\Enums\NivelAmbito;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ámbito donde un usuario puede operar en una empresa (con rol opcional).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $usuario_id
 * @property int|null $role_id
 * @property NivelAmbito $nivel
 * @property int|null $region_id
 * @property int|null $zona_id
 * @property int|null $sucursal_id
 * @property int|null $nodo_operativo_id
 * @property int|null $caja_id
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property bool $activa
 * @property int|null $asignado_por
 * @property CarbonImmutable|null $revocada_en
 * @property int|null $revocada_por
 * @property-read User $usuario
 * @property-read Rol|null $rol
 */
class AsignacionOrganizacional extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'asignaciones_organizacionales';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'nivel' => NivelAmbito::class,
            'vigente_desde' => 'datetime',
            'vigente_hasta' => 'datetime',
            'revocada_en' => 'datetime',
            'activa' => 'boolean',
        ];
    }

    /**
     * @param  Builder<self>  $consulta
     */
    public function scopeVigentes(Builder $consulta): void
    {
        $consulta->where('activa', true)
            ->where('vigente_desde', '<=', now())
            ->where(fn (Builder $q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', now()));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * @return BelongsTo<Rol, $this>
     */
    public function rol(): BelongsTo
    {
        return $this->belongsTo(Rol::class, 'role_id');
    }
}
