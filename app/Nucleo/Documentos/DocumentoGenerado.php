<?php

namespace App\Nucleo\Documentos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Registro inmutable de un PDF generado (tabla documentos_generados).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $tipo
 * @property string $vista
 * @property string $disco
 * @property string $ruta
 * @property string $hash_sha256
 * @property int $tamano_bytes
 * @property string|null $referencia_tipo
 * @property int|null $referencia_id
 * @property int|null $generado_por
 * @property CarbonImmutable $generado_en
 */
class DocumentoGenerado extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'documentos_generados';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['generado_en' => 'datetime', 'tamano_bytes' => 'integer', 'referencia_id' => 'integer'];
    }
}
