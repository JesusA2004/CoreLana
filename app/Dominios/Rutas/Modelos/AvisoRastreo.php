<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Versión publicada (inmutable) del aviso de privacidad del rastreo en jornada.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $version
 * @property string $titulo
 * @property string $texto
 * @property CarbonImmutable $vigente_desde
 * @property int|null $publicado_por
 */
class AvisoRastreo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'avisos_rastreo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['vigente_desde' => 'immutable_datetime'];
    }
}
