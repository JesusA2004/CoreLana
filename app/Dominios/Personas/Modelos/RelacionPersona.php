<?php

namespace App\Dominios\Personas\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tabla relaciones_personas (dominio Personas).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $uuid
 * @property int $persona_id
 * @property int $persona_relacionada_id
 * @property string $tipo
 * @property bool $vigente
 */
class RelacionPersona extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'relaciones_personas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['vigente' => 'boolean', 'vigente_desde' => 'date', 'vigente_hasta' => 'date'];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /** @return BelongsTo<Persona, $this> */
    public function personaRelacionada(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_relacionada_id');
    }
}
