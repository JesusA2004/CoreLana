<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Modelos;

use App\Dominios\Cobranza\Enums\CanalGestion;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Gestión de cobranza (bitácora inmutable: trigger corelana_prohibir_modificacion).
 * La ubicación (geography) se escribe con SQL de PostGIS y se lee con ST_Y/ST_X (ver ServicioGestiones).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $persona_id
 * @property int $gestor_id
 * @property int $sucursal_id
 * @property int|null $ruta_id
 * @property int|null $cobertura_id
 * @property CanalGestion $canal
 * @property int $resultado_id
 * @property string $resultado_clave
 * @property string|null $comentario
 * @property string|null $precision_metros
 * @property int|null $visita_campo_id
 * @property CarbonImmutable $fecha_gestion
 * @property CarbonImmutable $registrado_en
 * @property bool $offline
 * @property string|null $uuid_cliente
 * @property int|null $operacion_offline_id
 * @property string|null $siguiente_accion
 * @property CarbonImmutable|null $siguiente_accion_fecha
 * @property CarbonImmutable|null $created_at
 */
class GestionCobranza extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'gestiones_cobranza';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['ubicacion'];

    protected function casts(): array
    {
        return [
            'canal' => CanalGestion::class,
            'fecha_gestion' => 'datetime', 'registrado_en' => 'datetime', 'siguiente_accion_fecha' => 'date',
            'offline' => 'boolean',
        ];
    }
}
