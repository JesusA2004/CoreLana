<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Fila de la tabla preliminar de amortización (tabla_preliminar_cuotas, inmutable).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $condiciones_aprobadas_id
 * @property int $numero
 * @property CarbonImmutable $fecha_inicio
 * @property CarbonImmutable $fecha_vencimiento
 * @property int $dias
 * @property BigDecimal $saldo_inicial
 * @property BigDecimal $capital
 * @property BigDecimal $interes
 * @property BigDecimal $iva_interes
 * @property BigDecimal $conceptos
 * @property BigDecimal $iva_conceptos
 * @property BigDecimal $total
 * @property BigDecimal $saldo_final
 * @property BigDecimal $interes_capitalizado
 * @property bool $es_gracia
 */
class CuotaPreliminar extends Model
{
    use PerteneceAEmpresa;

    public const MONTOS = ['saldo_inicial', 'capital', 'interes', 'iva_interes', 'conceptos', 'iva_conceptos', 'total', 'saldo_final', 'interes_capitalizado'];

    public $timestamps = false;

    protected $table = 'tabla_preliminar_cuotas';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        $casts = ['numero' => 'integer', 'dias' => 'integer', 'es_gracia' => 'boolean', 'fecha_inicio' => 'date', 'fecha_vencimiento' => 'date'];
        foreach (self::MONTOS as $m) {
            $casts[$m] = CastDecimal::class.':2';
        }

        return $casts;
    }

    /** @return HasMany<ConceptoCuotaPreliminar, $this> */
    public function detalleConceptos(): HasMany
    {
        return $this->hasMany(ConceptoCuotaPreliminar::class, 'tabla_preliminar_cuota_id');
    }
}
