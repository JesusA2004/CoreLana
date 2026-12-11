<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Delegación temporal de permisos de un usuario (delegante) a otro (delegado).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $delegante_id
 * @property int $delegado_id
 * @property string $motivo
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable $vigente_hasta
 * @property CarbonImmutable|null $revocada_en
 * @property int|null $revocada_por
 * @property int|null $creada_por
 */
class Delegacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'delegaciones';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['vigente_desde' => 'datetime', 'vigente_hasta' => 'datetime', 'revocada_en' => 'datetime'];
    }

    /**
     * @param  Builder<self>  $consulta
     */
    public function scopeVigentes(Builder $consulta): void
    {
        $consulta->whereNull('revocada_en')->where('vigente_desde', '<=', now())->where('vigente_hasta', '>', now());
    }

    /**
     * @return BelongsToMany<Permiso, $this>
     */
    public function permisos(): BelongsToMany
    {
        return $this->belongsToMany(Permiso::class, 'delegaciones_permisos', 'delegacion_id', 'permission_id');
    }
}
