<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Voto de autorización o rechazo (INMUTABLE, uno por usuario y solicitud).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_reestructura_id
 * @property int $usuario_id
 * @property string $decision
 * @property string|null $comentario
 * @property BigDecimal|null $monto_evaluado
 * @property string $permiso
 * @property CarbonImmutable|null $created_at
 */
class AutorizacionReestructura extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'autorizaciones_reestructura';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['monto_evaluado' => CastDecimal::class.':2', 'created_at' => 'immutable_datetime'];
    }
}
