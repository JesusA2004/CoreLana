<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Dominios\Organizacion\Enums\TipoGeocerca;
use App\Dominios\Organizacion\Enums\VinculoGeocerca;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Geocerca: círculo (centro + radio, guardado también como polígono con ST_Buffer)
 * o polígono/multipolígono. geometria = geography(MultiPolygon,4326).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $nombre
 * @property TipoGeocerca $tipo
 * @property string|null $radio_metros
 * @property VinculoGeocerca|null $vinculo_tipo
 * @property int|null $vinculo_id
 * @property bool $activa
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Geocerca extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'geocercas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['centro', 'geometria'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoGeocerca::class,
            'vinculo_tipo' => VinculoGeocerca::class,
            'activa' => 'boolean',
        ];
    }
}
