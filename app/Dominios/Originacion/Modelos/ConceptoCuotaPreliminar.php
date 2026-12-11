<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $empresa_id
 * @property int $tabla_preliminar_cuota_id
 * @property string $codigo
 * @property string $tipo_concepto
 * @property BigDecimal $monto
 * @property BigDecimal $iva
 */
class ConceptoCuotaPreliminar extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'tabla_preliminar_conceptos';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['monto' => CastDecimal::class.':2', 'iva' => CastDecimal::class.':2'];
    }
}
