<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Modelos;

use App\Dominios\Migracion\Enums\TipoMapeo;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property TipoMapeo $tipo
 * @property string $valor_origen
 * @property int|null $destino_id
 * @property string|null $destino_valor
 * @property bool $automatico
 * @property int|null $creado_por
 */
class MapeoMigracion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'mapeos_migracion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['tipo' => TipoMapeo::class, 'automatico' => 'boolean'];
    }
}
