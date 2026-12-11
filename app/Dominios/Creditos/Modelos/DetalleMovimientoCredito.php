<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Renglón inmutable de un movimiento: cuota × concepto × efecto, con importe con signo.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $movimiento_id
 * @property int $credito_id
 * @property int|null $cuota_id
 * @property int|null $concepto_cuota_id
 * @property string $categoria categoría de concepto o 'saldo_a_favor'
 * @property string|null $tipo_concepto
 * @property string $efecto
 * @property BigDecimal $monto
 * @property bool $es_pago_adelantado
 * @property int|null $dias_vencido_cuota
 */
class DetalleMovimientoCredito extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'detalles_movimiento_credito';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'monto' => CastDecimal::class.':2', 'es_pago_adelantado' => 'boolean', 'dias_vencido_cuota' => 'integer',
        ];
    }
}
