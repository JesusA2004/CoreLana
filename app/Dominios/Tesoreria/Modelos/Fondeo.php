<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Dominios\Tesoreria\Enums\DestinoFondeo;
use App\Dominios\Tesoreria\Enums\TipoTraslado;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fondeo: tesorería (cuenta bancaria) → sucursal / caja / otra cuenta bancaria.
 *
 * @property int $cuenta_bancaria_origen_id
 * @property DestinoFondeo $destino_tipo
 * @property int|null $destino_sucursal_id
 * @property int|null $destino_caja_id
 * @property string|null $destino_caja_uuid
 * @property-read CuentaBancaria $cuentaOrigen
 */
class Fondeo extends TrasladoTesoreria
{
    protected $table = 'fondeos';

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'destino_tipo' => DestinoFondeo::class,
            'cuenta_bancaria_origen_id' => 'integer',
            'destino_sucursal_id' => 'integer',
            'destino_caja_id' => 'integer',
        ]);
    }

    public function tipoTraslado(): TipoTraslado
    {
        return TipoTraslado::Fondeo;
    }

    public function sucursalAmbito(): ?int
    {
        return $this->destino_sucursal_id;
    }

    /** @return BelongsTo<CuentaBancaria, $this> */
    public function cuentaOrigen(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class, 'cuenta_bancaria_origen_id');
    }
}
