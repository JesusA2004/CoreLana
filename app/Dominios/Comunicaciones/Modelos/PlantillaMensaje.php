<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Modelos;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Plantilla versionada: editar crea una versión nueva y desactiva la anterior.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property CanalNotificacion $canal
 * @property string $idioma
 * @property int $version
 * @property CategoriaNotificacion $categoria
 * @property string|null $asunto
 * @property string $cuerpo
 * @property bool $activa
 * @property int|null $creada_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PlantillaMensaje extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'plantillas_mensaje';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'canal' => CanalNotificacion::class,
            'categoria' => CategoriaNotificacion::class,
            'activa' => 'boolean',
            'version' => 'integer',
        ];
    }
}
