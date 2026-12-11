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
 * Bandera regulatoria de un crédito reestructurado/renovado (INMUTABLE): conteo, estado y atraso
 * previos, si estaba en cartera vencida y los pagos sostenidos requeridos para regularizarlo.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $solicitud_reestructura_id
 * @property string $tipo
 * @property int $numero
 * @property CarbonImmutable $fecha
 * @property string $estado_credito_previo
 * @property int $dias_atraso_previo
 * @property BigDecimal $saldo_previo
 * @property bool $cartera_vencida_al_reestructurar
 * @property int $pagos_sostenidos_requeridos
 * @property string|null $version_condiciones_uuid
 * @property CarbonImmutable|null $created_at
 */
class RegistroReestructura extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'registros_reestructura';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'fecha' => 'immutable_date',
            'saldo_previo' => CastDecimal::class.':2',
            'cartera_vencida_al_reestructurar' => 'boolean',
            'numero' => 'integer', 'dias_atraso_previo' => 'integer', 'pagos_sostenidos_requeridos' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
