<?php

namespace App\Dominios\Personas\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Tabla documentos (dominio Personas).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $uuid
 * @property int $persona_id
 * @property string $tipo
 * @property string $disco
 * @property string $ruta
 * @property string $nombre_original
 * @property string $mime
 * @property int $tamano_bytes
 * @property string $hash_sha256
 * @property string $estado
 * @property Carbon|null $validado_en
 */
class Documento extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'documentos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['validado_en' => 'datetime', 'vigente_hasta' => 'date', 'tamano_bytes' => 'integer'];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
