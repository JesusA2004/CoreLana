<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Descuento al desembolso (editable solo con la solicitud en pendiente; trigger).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_desembolso_id
 * @property TipoDescuento $tipo
 * @property string $codigo
 * @property string $descripcion
 * @property BigDecimal $monto
 * @property BigDecimal $iva
 * @property BigDecimal $total
 * @property string $categoria_lendus
 * @property string $concepto_contable
 * @property string|null $concepto_contable_iva
 * @property string $cuenta_contable
 * @property int|null $credito_liquidado_id
 * @property CarbonImmutable|null $fecha_cotizacion
 * @property string $origen
 * @property int|null $registrado_por
 * @property CarbonImmutable|null $created_at
 */
class DescuentoDesembolso extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'descuentos_desembolso';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'total'];

    protected function casts(): array
    {
        return [
            'solicitud_desembolso_id' => 'integer',
            'credito_liquidado_id' => 'integer',
            'registrado_por' => 'integer',
            'tipo' => TipoDescuento::class,
            'monto' => CastDecimal::class.':2',
            'iva' => CastDecimal::class.':2',
            'total' => CastDecimal::class.':2',
            'fecha_cotizacion' => 'immutable_date',
            'created_at' => 'immutable_datetime',
        ];
    }
}
