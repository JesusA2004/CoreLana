<?php

namespace App\Dominios\Contabilidad\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Línea de una regla: el importe del concepto se carga a una cuenta y se abona a otra
 * (cada línea cuadra por construcción). La cuenta puede ser fija (cuenta_*_id) o
 * aportada por el evento a través de una variable (variable_*), p. ej. medio_pago.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $regla_id
 * @property string $concepto
 * @property int|null $cuenta_cargo_id
 * @property string|null $variable_cargo
 * @property string|null $tercero_cargo
 * @property int|null $cuenta_abono_id
 * @property string|null $variable_abono
 * @property string|null $tercero_abono
 * @property string|null $descripcion
 * @property int $orden
 * @property-read CuentaContable|null $cuentaCargo
 * @property-read CuentaContable|null $cuentaAbono
 */
class LineaReglaContabilizacion extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'lineas_reglas_contabilizacion';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cuenta_cargo_id' => 'integer',
            'cuenta_abono_id' => 'integer',
            'orden' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ReglaContabilizacion, $this>
     */
    public function regla(): BelongsTo
    {
        return $this->belongsTo(ReglaContabilizacion::class, 'regla_id');
    }

    /**
     * @return BelongsTo<CuentaContable, $this>
     */
    public function cuentaCargo(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_cargo_id');
    }

    /**
     * @return BelongsTo<CuentaContable, $this>
     */
    public function cuentaAbono(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_abono_id');
    }
}
