<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Configuración tipada por empresa (clave/valor). Usar ServicioConfiguracion.
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $clave
 * @property TipoConfiguracion $tipo
 * @property mixed $valor
 * @property string|null $descripcion
 * @property int|null $actualizado_por
 */
class Configuracion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'configuraciones';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['tipo' => TipoConfiguracion::class, 'valor' => 'json'];
    }
}
