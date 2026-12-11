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
 * Fotografía INMUTABLE de una simulación (comparativo para el cliente).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_reestructura_id
 * @property int $numero
 * @property CarbonImmutable $fecha
 * @property array<string, mixed> $saldo_actual
 * @property array<string, mixed> $condiciones_anteriores
 * @property array<string, mixed> $condiciones_nuevas
 * @property array<string, mixed> $tabla_nueva
 * @property BigDecimal $total_liquidacion
 * @property BigDecimal $monto_capitalizado
 * @property BigDecimal $nuevo_principal
 * @property BigDecimal $costo_restante_anterior
 * @property BigDecimal $costo_total_nuevo
 * @property BigDecimal $diferencia
 * @property BigDecimal|null $cat_anterior
 * @property BigDecimal|null $cat_nuevo
 * @property int|null $generado_por
 * @property CarbonImmutable|null $created_at
 */
class SimulacionReestructura extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'simulaciones_reestructura';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';

        return [
            'fecha' => 'immutable_date',
            'saldo_actual' => 'array', 'condiciones_anteriores' => 'array', 'condiciones_nuevas' => 'array', 'tabla_nueva' => 'array',
            'total_liquidacion' => $dos, 'monto_capitalizado' => $dos, 'nuevo_principal' => $dos,
            'costo_restante_anterior' => $dos, 'costo_total_nuevo' => $dos, 'diferencia' => $dos,
            'cat_anterior' => CastDecimal::class.':12', 'cat_nuevo' => CastDecimal::class.':12',
            'numero' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
