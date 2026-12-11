<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Modelos;

use App\Dominios\Impresion\Enums\TipoRecurso;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Logotipo o fondo subido para tickets: original + raster PBM de 1 bit al ancho del papel.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $nombre
 * @property TipoRecurso $tipo
 * @property int $ancho_papel
 * @property string $disco
 * @property string $ruta_original
 * @property string $ruta_raster
 * @property string $mime
 * @property int $tamano_bytes
 * @property int $ancho_original
 * @property int $alto_original
 * @property int $ancho_px
 * @property int $alto_px
 * @property int $intensidad
 * @property string $sha256_original
 * @property string $sha256_raster
 * @property int|null $subido_por
 * @property CarbonImmutable|null $eliminado_en
 * @property int|null $eliminado_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class RecursoTicket extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'recursos_ticket';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoRecurso::class,
            'ancho_papel' => 'integer',
            'tamano_bytes' => 'integer',
            'ancho_original' => 'integer',
            'alto_original' => 'integer',
            'ancho_px' => 'integer',
            'alto_px' => 'integer',
            'intensidad' => 'integer',
            'eliminado_en' => 'immutable_datetime',
        ];
    }
}
