<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Concepto de una cuota. saldo = exigible − pagado − condonado + ajustado (columna generada).
 * Solo LibroCredito modifica exigible/pagado/condonado/ajustado/devengado.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $cuota_id
 * @property CategoriaConcepto $categoria
 * @property TipoConcepto $tipo_concepto
 * @property string $codigo
 * @property BigDecimal $monto_programado
 * @property BigDecimal $exigible
 * @property BigDecimal $pagado
 * @property BigDecimal $condonado
 * @property BigDecimal $ajustado
 * @property BigDecimal $devengado
 * @property BigDecimal $saldo
 * @property CarbonImmutable|null $devengo_inicio
 * @property CarbonImmutable|null $devengo_fin
 * @property BigDecimal $devengo_base
 * @property BigDecimal|null $devengo_monto
 */
class ConceptoCuota extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'conceptos_cuota';

    protected $guarded = ['id', 'empresa_id', 'saldo'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';

        return [
            'categoria' => CategoriaConcepto::class, 'tipo_concepto' => TipoConcepto::class,
            'monto_programado' => $dos, 'exigible' => $dos, 'pagado' => $dos, 'condonado' => $dos,
            'ajustado' => $dos, 'saldo' => $dos, 'devengado' => CastDecimal::class.':12',
            'devengo_base' => CastDecimal::class.':12', 'devengo_monto' => CastDecimal::class.':12',
            'devengo_inicio' => 'date', 'devengo_fin' => 'date',
        ];
    }
}
