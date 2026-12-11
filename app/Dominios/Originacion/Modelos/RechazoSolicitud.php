<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Rechazo inmutable de una solicitud (quién, cuándo, motivo de catálogo copiado y texto libre).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property int $persona_id
 * @property int $cliente_id
 * @property int|null $motivo_rechazo_id
 * @property string|null $motivo_clave
 * @property string $categoria
 * @property string $comentario
 * @property string $instancia
 * @property string $estado_al_rechazar
 * @property int|null $rechazado_por
 * @property CarbonImmutable $rechazado_en
 */
class RechazoSolicitud extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'rechazos_solicitud';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['rechazado_en' => 'datetime'];
    }
}
