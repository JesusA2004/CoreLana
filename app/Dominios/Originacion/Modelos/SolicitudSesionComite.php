<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Punto de agenda: una solicitud dentro de una sesión de comité, con su conteo de votos.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $sesion_comite_id
 * @property int $solicitud_credito_id
 * @property int $orden
 * @property string|null $resultado
 * @property int $votos_favor
 * @property int $votos_contra
 * @property int $abstenciones
 * @property CarbonImmutable|null $resuelta_en
 * @property-read SesionComite $sesion
 * @property-read SolicitudCredito $solicitud
 */
class SolicitudSesionComite extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'solicitudes_sesion_comite';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'orden' => 'integer', 'votos_favor' => 'integer', 'votos_contra' => 'integer',
            'abstenciones' => 'integer', 'resuelta_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<SesionComite, $this> */
    public function sesion(): BelongsTo
    {
        return $this->belongsTo(SesionComite::class, 'sesion_comite_id');
    }

    /** @return BelongsTo<SolicitudCredito, $this> */
    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudCredito::class, 'solicitud_credito_id');
    }

    /** @return HasMany<VotoComite, $this> */
    public function votos(): HasMany
    {
        return $this->hasMany(VotoComite::class, 'solicitud_sesion_comite_id');
    }
}
