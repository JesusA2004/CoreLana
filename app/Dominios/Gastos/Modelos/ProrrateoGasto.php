<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Modelos;

use App\Dominios\Gastos\Enums\TipoDestinoProrrateo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Models\User;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Renglón de prorrateo de un gasto compartido (solo editable en borrador; Σ verificada por trigger diferido).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $gasto_id
 * @property TipoDestinoProrrateo $destino_tipo
 * @property int|null $usuario_id
 * @property int|null $ruta_id
 * @property int|null $sucursal_id
 * @property BigDecimal $porcentaje
 * @property BigDecimal $monto
 * @property-read User|null $usuario
 * @property-read Ruta|null $ruta
 * @property-read Sucursal|null $sucursal
 */
class ProrrateoGasto extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'prorrateos_gasto';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'destino_tipo' => TipoDestinoProrrateo::class,
            'porcentaje' => CastDecimal::class.':6',
            'monto' => CastDecimal::class.':2',
            'gasto_id' => 'integer',
            'usuario_id' => 'integer',
            'ruta_id' => 'integer',
            'sucursal_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /** @return BelongsTo<Ruta, $this> */
    public function ruta(): BelongsTo
    {
        return $this->belongsTo(Ruta::class, 'ruta_id');
    }

    /** @return BelongsTo<Sucursal, $this> */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }
}
