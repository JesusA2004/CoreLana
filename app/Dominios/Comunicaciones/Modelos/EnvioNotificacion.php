<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Modelos;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\EstadoEnvio;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un intento de entrega por canal. La clave de idempotencia (UNIQUE) impide que el mismo
 * evento de negocio se envíe dos veces al mismo destinatario por el mismo canal.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $notificacion_id
 * @property CanalNotificacion $canal
 * @property string $proveedor
 * @property EstadoEnvio $estado
 * @property string|null $destino_enmascarado
 * @property string|null $asunto
 * @property string $cuerpo
 * @property int $intentos
 * @property string|null $error
 * @property string|null $motivo_descarte
 * @property string|null $id_externo
 * @property string|null $codigo_error
 * @property CarbonImmutable|null $ultimo_intento_en
 * @property string $clave_idempotencia
 * @property CarbonImmutable|null $programado_para
 * @property CarbonImmutable|null $bloqueado_hasta
 * @property CarbonImmutable|null $enviado_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Notificacion $notificacion
 */
class EnvioNotificacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'envios_notificacion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'canal' => CanalNotificacion::class,
            'estado' => EstadoEnvio::class,
            'intentos' => 'integer',
            'programado_para' => 'datetime',
            'bloqueado_hasta' => 'datetime',
            'enviado_en' => 'datetime',
            'ultimo_intento_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<Notificacion, $this> */
    public function notificacion(): BelongsTo
    {
        return $this->belongsTo(Notificacion::class, 'notificacion_id');
    }
}
