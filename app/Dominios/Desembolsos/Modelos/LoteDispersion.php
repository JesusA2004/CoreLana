<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Layout bancario exportado para carga manual en la banca electrónica (INMUTABLE).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int $cuenta_bancaria_id
 * @property string $formato
 * @property int $operaciones
 * @property BigDecimal $total
 * @property string $disco
 * @property string $ruta
 * @property string $hash_sha256
 * @property int|null $generado_por
 * @property CarbonImmutable $created_at
 */
class LoteDispersion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'lotes_dispersion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'cuenta_bancaria_id' => 'integer',
            'operaciones' => 'integer',
            'generado_por' => 'integer',
            'total' => CastDecimal::class.':2',
            'created_at' => 'immutable_datetime',
        ];
    }
}
