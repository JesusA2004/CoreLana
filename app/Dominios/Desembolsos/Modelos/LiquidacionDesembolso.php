<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Liquidación del crédito anterior con el descuento por refinanciamiento (relación renueva / refinancia /
 * unifica entre créditos). INMUTABLE. Reestructuras puede proyectarla a relaciones_creditos.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $desembolso_id
 * @property int $descuento_desembolso_id
 * @property int $credito_anterior_id
 * @property int $credito_nuevo_id
 * @property string $tipo_relacion
 * @property BigDecimal $monto
 * @property string $movimiento_credito_uuid
 * @property bool $liquidado
 * @property string $estado_credito_anterior
 * @property CarbonImmutable $created_at
 */
class LiquidacionDesembolso extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'liquidaciones_desembolso';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'desembolso_id' => 'integer',
            'descuento_desembolso_id' => 'integer',
            'credito_anterior_id' => 'integer',
            'credito_nuevo_id' => 'integer',
            'monto' => CastDecimal::class.':2',
            'liquidado' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }
}
