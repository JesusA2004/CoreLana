<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Dominios\Tesoreria\Enums\OrigenMovimiento;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Movimiento bancario INMUTABLE (trigger corelana_prohibir_modificacion). Su estado de
 * conciliación se deriva de partidas_conciliacion / conciliaciones_bancarias.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $cuenta_bancaria_id
 * @property CarbonImmutable $fecha_operacion
 * @property CarbonImmutable $fecha_valor
 * @property CarbonImmutable $registrado_en
 * @property BigDecimal $cargo
 * @property BigDecimal $abono
 * @property BigDecimal|null $saldo_reportado
 * @property string|null $referencia
 * @property string|null $referencia_normalizada
 * @property string $concepto
 * @property OrigenMovimiento $origen
 * @property int|null $estado_cuenta_id
 * @property int|null $numero_linea
 * @property string $hash_linea
 * @property int|null $movimiento_revertido_id
 * @property int|null $registrado_por
 * @property array<string, mixed>|null $metadatos
 * @property-read CuentaBancaria $cuentaBancaria
 */
class MovimientoBancario extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'movimientos_bancarios';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'fecha_operacion' => 'immutable_date',
            'fecha_valor' => 'immutable_date',
            'registrado_en' => 'immutable_datetime',
            'cargo' => CastDecimal::class.':2',
            'abono' => CastDecimal::class.':2',
            'saldo_reportado' => CastDecimal::class.':2',
            'origen' => OrigenMovimiento::class,
            'metadatos' => 'array',
            'cuenta_bancaria_id' => 'integer',
        ];
    }

    /** @return BelongsTo<CuentaBancaria, $this> */
    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class);
    }

    public function sentido(): SentidoMovimiento
    {
        return $this->abono->isPositive() ? SentidoMovimiento::Abono : SentidoMovimiento::Cargo;
    }

    public function monto(): BigDecimal
    {
        return $this->abono->isPositive() ? $this->abono : $this->cargo;
    }

    public static function normalizarReferencia(?string $referencia): ?string
    {
        if ($referencia === null) {
            return null;
        }
        $normalizada = (string) preg_replace('/[^0-9A-Z]/', '', strtoupper(trim($referencia)));

        return $normalizada === '' ? null : substr($normalizada, 0, 100);
    }
}
