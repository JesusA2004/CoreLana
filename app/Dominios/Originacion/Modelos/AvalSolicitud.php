<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\RelacionPersona;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aval / obligado solidario de la solicitud, respaldado por una relación vigente de Personas.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property int $persona_id
 * @property int $relacion_persona_id
 * @property string $tipo
 * @property bool $vigente
 * @property int|null $registrado_por
 * @property-read Persona $persona
 */
class AvalSolicitud extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'avales_solicitud';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['vigente' => 'boolean'];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /** @return BelongsTo<RelacionPersona, $this> */
    public function relacion(): BelongsTo
    {
        return $this->belongsTo(RelacionPersona::class, 'relacion_persona_id');
    }
}
