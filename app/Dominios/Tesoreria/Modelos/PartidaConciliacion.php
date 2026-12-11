<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $empresa_id
 * @property int $conciliacion_id
 * @property string $lado
 * @property int|null $movimiento_bancario_id
 * @property string|null $operacion_tipo
 * @property int|null $operacion_id
 * @property string|null $operacion_uuid
 * @property BigDecimal $monto
 * @property bool $activa
 * @property-read MovimientoBancario|null $movimientoBancario
 */
class PartidaConciliacion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'partidas_conciliacion';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'monto' => CastDecimal::class.':2',
            'activa' => 'boolean',
            'movimiento_bancario_id' => 'integer',
            'operacion_id' => 'integer',
        ];
    }

    /** @return BelongsTo<MovimientoBancario, $this> */
    public function movimientoBancario(): BelongsTo
    {
        return $this->belongsTo(MovimientoBancario::class);
    }
}
