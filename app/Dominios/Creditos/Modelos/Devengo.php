<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Devengo diario inmutable de interés ordinario (escala 12) por crédito.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $cuota_id
 * @property CarbonImmutable $fecha
 * @property string $tipo
 * @property BigDecimal $monto
 * @property BigDecimal $acumulado_cuota
 * @property BigDecimal $monto_contable
 * @property BigDecimal $iva_contable
 * @property bool $cartera_vencida
 */
class Devengo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'devengos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $doce = CastDecimal::class.':12';

        return [
            'fecha' => 'date', 'monto' => $doce, 'acumulado_cuota' => $doce,
            'monto_contable' => CastDecimal::class.':2', 'iva_contable' => CastDecimal::class.':2',
            'cartera_vencida' => 'boolean',
        ];
    }
}
