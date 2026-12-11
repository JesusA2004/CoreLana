<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Metadatos de una evidencia de visita (el archivo vive en el disco, ruta empresas/{uuid}/...).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $visita_investigacion_id
 * @property string $tipo
 * @property string $disco
 * @property string $ruta
 * @property string $mime
 * @property int $tamano_bytes
 * @property string $hash_sha256
 * @property CarbonImmutable $capturada_en
 * @property string|null $descripcion
 */
class EvidenciaVisita extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'evidencias_visita';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['capturada_en' => 'datetime', 'tamano_bytes' => 'integer'];
    }
}
