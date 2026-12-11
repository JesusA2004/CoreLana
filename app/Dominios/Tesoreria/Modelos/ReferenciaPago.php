<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $referenciable_tipo
 * @property int $referenciable_id
 * @property string|null $referenciable_uuid
 * @property string $referencia
 * @property string $algoritmo
 * @property bool $vigente
 * @property CarbonImmutable|null $revocada_en
 * @property int|null $generada_por
 * @property CarbonImmutable|null $created_at
 */
class ReferenciaPago extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'referencias_pago';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'referenciable_id' => 'integer',
            'vigente' => 'boolean',
            'revocada_en' => 'immutable_datetime',
        ];
    }
}
