<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Dominios\Tesoreria\Enums\OrigenRemesa;
use App\Dominios\Tesoreria\Enums\TipoTraslado;

/**
 * Remesa: sucursal / caja → cuenta bancaria concentradora (o de tesorería).
 *
 * @property OrigenRemesa $origen_tipo
 * @property int $origen_sucursal_id
 * @property int|null $origen_caja_id
 * @property string|null $origen_caja_uuid
 */
class Remesa extends TrasladoTesoreria
{
    protected $table = 'remesas';

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'origen_tipo' => OrigenRemesa::class,
            'origen_sucursal_id' => 'integer',
            'origen_caja_id' => 'integer',
        ]);
    }

    public function tipoTraslado(): TipoTraslado
    {
        return TipoTraslado::Remesa;
    }

    public function sucursalAmbito(): ?int
    {
        return $this->origen_sucursal_id;
    }
}
