<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Devolución inmutable al promotor con observaciones (mesa de control / análisis).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property string $estado_origen
 * @property string $observaciones
 * @property int $devuelto_por
 * @property CarbonImmutable $devuelto_en
 */
class DevolucionSolicitud extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'devoluciones_solicitud';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['devuelto_en' => 'datetime'];
    }
}
