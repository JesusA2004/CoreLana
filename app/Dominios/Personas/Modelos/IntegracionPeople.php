<?php

namespace App\Dominios\Personas\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tabla integraciones_people (dominio Personas).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $people_empresa_id
 * @property bool $activa
 * @property Carbon|null $ultimo_server_time
 */
class IntegracionPeople extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'integraciones_people';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['activa' => 'boolean', 'ultimo_server_time' => 'datetime', 'ultima_sincronizacion_en' => 'datetime', 'ultimo_resumen' => 'array'];
    }
}
