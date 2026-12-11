<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Resultado de gestión del catálogo configurable por empresa.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property bool $es_contacto
 * @property bool $requiere_promesa
 * @property bool $requiere_siguiente_accion
 * @property bool $activo
 * @property int $orden
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ResultadoGestion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'resultados_gestion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'es_contacto' => 'boolean', 'requiere_promesa' => 'boolean', 'requiere_siguiente_accion' => 'boolean',
            'activo' => 'boolean', 'orden' => 'integer',
        ];
    }
}
