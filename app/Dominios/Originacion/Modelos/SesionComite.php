<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $comite_id
 * @property CarbonImmutable $fecha_sesion
 * @property string $estado
 * @property int $quorum
 * @property int $miembros_convocados
 * @property int|null $abierta_por
 * @property CarbonImmutable|null $cerrada_en
 * @property-read Comite $comite
 */
class SesionComite extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'sesiones_comite';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['fecha_sesion' => 'datetime', 'cerrada_en' => 'datetime', 'quorum' => 'integer', 'miembros_convocados' => 'integer'];
    }

    /** @return BelongsTo<Comite, $this> */
    public function comite(): BelongsTo
    {
        return $this->belongsTo(Comite::class);
    }

    /** @return HasMany<SolicitudSesionComite, $this> */
    public function agenda(): HasMany
    {
        return $this->hasMany(SolicitudSesionComite::class, 'sesion_comite_id')->orderBy('orden');
    }
}
