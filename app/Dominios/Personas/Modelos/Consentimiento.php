<?php

namespace App\Dominios\Personas\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Tabla consentimientos (dominio Personas).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $uuid
 * @property int $persona_id
 * @property string $tipo
 * @property string $version_texto
 * @property Carbon $otorgado_en
 * @property Carbon|null $revocado_en
 */
class Consentimiento extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'consentimientos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['otorgado_en' => 'datetime', 'revocado_en' => 'datetime', 'evidencia' => 'array'];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
