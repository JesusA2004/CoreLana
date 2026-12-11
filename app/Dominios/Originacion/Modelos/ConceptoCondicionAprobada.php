<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Cargo/seguro de la versión de producto tal como quedó aprobado (inmutable).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $condiciones_aprobadas_id
 * @property string $codigo
 * @property string $nombre
 * @property string $clase
 * @property string $tipo_concepto
 * @property string $momento
 * @property string $forma_cobro
 * @property string $tipo_calculo
 * @property BigDecimal|null $monto
 * @property BigDecimal|null $tasa
 * @property bool $aplica_iva
 * @property BigDecimal|null $monto_inicial
 * @property BigDecimal|null $iva_inicial
 */
class ConceptoCondicionAprobada extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'conceptos_condiciones_aprobadas';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'monto' => CastDecimal::class.':2', 'tasa' => CastDecimal::class.':12', 'aplica_iva' => 'boolean',
            'monto_inicial' => CastDecimal::class.':2', 'iva_inicial' => CastDecimal::class.':2',
        ];
    }
}
