<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Desglose por denominación de una entrega (momento entrega = cajero; recepcion = coordinadora). Inmutable.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $entrega_id
 * @property string $momento
 * @property int $denominacion_id
 * @property int $cantidad
 * @property BigDecimal $importe
 * @property-read Denominacion $denominacion
 */
class EntregaDenominacion extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'entrega_denominaciones';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'entrega_id' => 'integer',
            'denominacion_id' => 'integer',
            'cantidad' => 'integer',
            'importe' => CastDecimal::class.':2',
        ];
    }

    /**
     * @return BelongsTo<Denominacion, $this>
     */
    public function denominacion(): BelongsTo
    {
        return $this->belongsTo(Denominacion::class);
    }
}
