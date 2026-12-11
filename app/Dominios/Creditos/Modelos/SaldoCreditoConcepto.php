<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Saldos por crédito × categoría (total, pagado, condonado, ajustado, saldo, pendiente, atrasado).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $credito_id
 * @property CategoriaConcepto $categoria
 * @property BigDecimal $total
 * @property BigDecimal $pagado
 * @property BigDecimal $condonado
 * @property BigDecimal $ajustado
 * @property BigDecimal $saldo
 * @property BigDecimal $pendiente
 * @property BigDecimal $atrasado
 * @property BigDecimal $devengado
 */
class SaldoCreditoConcepto extends Model
{
    use PerteneceAEmpresa;

    public const CREATED_AT = null;

    protected $table = 'saldos_credito_conceptos';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';

        return [
            'categoria' => CategoriaConcepto::class,
            'total' => $dos, 'pagado' => $dos, 'condonado' => $dos, 'ajustado' => $dos,
            'saldo' => $dos, 'pendiente' => $dos, 'atrasado' => $dos, 'devengado' => CastDecimal::class.':12',
        ];
    }
}
