<?php

namespace App\Dominios\Productos\Modelos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Productos\Enums\FormaCobro;
use App\Dominios\Productos\Enums\MomentoConcepto;
use App\Dominios\Productos\Enums\TipoCalculoConcepto;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Base común de cargos y seguros (conceptos configurables de una versión).
 *
 *  - tipo_calculo monto_fijo | por_cuota  -> usa `monto` (NUMERIC 24,2).
 *  - tipo_calculo porcentaje_monto | porcentaje_saldo -> usa `tasa` (fracción NUMERIC 20,12).
 *  - cuenta_contable_concepto: código de concepto que Contabilidad mapea a cuentas.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $version_producto_id
 * @property string $clave
 * @property string $nombre
 * @property MomentoConcepto $momento
 * @property FormaCobro $forma_cobro
 * @property TipoCalculoConcepto $tipo_calculo
 * @property BigDecimal|null $monto
 * @property BigDecimal|null $tasa
 * @property Frecuencia|null $periodicidad
 * @property bool $aplica_iva
 * @property string $cuenta_contable_concepto
 */
abstract class ConceptoConfigurable extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const CAMPOS_COMUNES = [
        'clave', 'nombre', 'momento', 'forma_cobro', 'tipo_calculo', 'monto', 'tasa',
        'periodicidad', 'aplica_iva', 'cuenta_contable_concepto',
    ];

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    /**
     * @return list<string>
     */
    abstract public static function campos(): array;

    protected function casts(): array
    {
        return [
            'momento' => MomentoConcepto::class,
            'forma_cobro' => FormaCobro::class,
            'tipo_calculo' => TipoCalculoConcepto::class,
            'monto' => CastDecimal::class.':2',
            'tasa' => CastDecimal::class.':12',
            'periodicidad' => Frecuencia::class,
            'aplica_iva' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<VersionProducto, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionProducto::class, 'version_producto_id');
    }
}
