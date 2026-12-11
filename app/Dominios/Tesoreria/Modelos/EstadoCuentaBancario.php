<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $cuenta_bancaria_id
 * @property int $layout_id
 * @property string $archivo_nombre
 * @property string $archivo_hash
 * @property string|null $archivo_ruta
 * @property CarbonImmutable|null $periodo_desde
 * @property CarbonImmutable|null $periodo_hasta
 * @property BigDecimal|null $saldo_inicial
 * @property BigDecimal|null $saldo_final
 * @property BigDecimal $total_cargos
 * @property BigDecimal $total_abonos
 * @property string $estado
 * @property int $lineas_leidas
 * @property int $lineas_importadas
 * @property int $lineas_duplicadas
 * @property int $lineas_invalidas
 * @property array<string, mixed> $reporte
 * @property int|null $importado_por
 * @property CarbonImmutable|null $created_at
 * @property-read CuentaBancaria $cuentaBancaria
 * @property-read LayoutEstadoCuenta $layout
 */
class EstadoCuentaBancario extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'estados_cuenta_bancarios';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'periodo_desde' => 'immutable_date',
            'periodo_hasta' => 'immutable_date',
            'saldo_inicial' => CastDecimal::class.':2',
            'saldo_final' => CastDecimal::class.':2',
            'total_cargos' => CastDecimal::class.':2',
            'total_abonos' => CastDecimal::class.':2',
            'lineas_leidas' => 'integer',
            'lineas_importadas' => 'integer',
            'lineas_duplicadas' => 'integer',
            'lineas_invalidas' => 'integer',
            'reporte' => 'array',
        ];
    }

    /** @return BelongsTo<CuentaBancaria, $this> */
    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class);
    }

    /** @return BelongsTo<LayoutEstadoCuenta, $this> */
    public function layout(): BelongsTo
    {
        return $this->belongsTo(LayoutEstadoCuenta::class);
    }
}
