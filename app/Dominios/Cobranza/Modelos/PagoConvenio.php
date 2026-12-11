<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Pago acordado del calendario de un convenio (fecha y monto inmutables).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $convenio_id
 * @property int $numero
 * @property CarbonImmutable $fecha
 * @property BigDecimal $monto
 * @property string $estado pendiente | cumplido | incumplido
 * @property BigDecimal $monto_cubierto
 * @property CarbonImmutable|null $evaluado_en
 */
class PagoConvenio extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'pagos_convenio';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'fecha' => 'date', 'evaluado_en' => 'datetime',
            'monto' => CastDecimal::class.':2', 'monto_cubierto' => CastDecimal::class.':2',
            'numero' => 'integer',
        ];
    }
}
