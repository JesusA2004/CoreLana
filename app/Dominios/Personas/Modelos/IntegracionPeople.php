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
 * @property array<string, string>|null $etags ETag por catálogo/consulta no sensible
 * @property array<string, string>|null $marcas_catalogos server_time de la primera página por catálogo
 * @property Carbon|null $movimientos_hasta último día revisado en /movimientos
 */
class IntegracionPeople extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'integraciones_people';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['activa' => 'boolean', 'ultimo_server_time' => 'datetime', 'ultima_sincronizacion_en' => 'datetime', 'ultimo_resumen' => 'array', 'etags' => 'array', 'marcas_catalogos' => 'array', 'movimientos_hasta' => 'date'];
    }
}
