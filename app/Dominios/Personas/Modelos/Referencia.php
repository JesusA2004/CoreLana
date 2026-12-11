<?php

namespace App\Dominios\Personas\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tabla referencias (dominio Personas).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $uuid
 * @property int $persona_id
 * @property int|null $persona_referencia_id
 * @property string $tipo
 * @property string $nombre
 * @property string|null $telefono_cifrado
 */
class Referencia extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'referencias';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['telefono_cifrado' => 'encrypted', 'verificada_en' => 'datetime'];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
