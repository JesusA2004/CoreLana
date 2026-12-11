<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\TipoComprobanteCaja;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Comprobante de caja con folio por sucursal y contenido congelado. Inmutable.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $sucursal_id
 * @property int $caja_id
 * @property int|null $sesion_id
 * @property TipoComprobanteCaja $tipo
 * @property string $folio
 * @property string $documento_tipo
 * @property int $documento_id
 * @property array<string, mixed> $datos
 * @property int $emitido_por
 * @property CarbonImmutable $emitido_en
 */
class ComprobanteCaja extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'comprobantes_caja';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'sucursal_id' => 'integer',
            'caja_id' => 'integer',
            'sesion_id' => 'integer',
            'tipo' => TipoComprobanteCaja::class,
            'documento_id' => 'integer',
            'datos' => 'array',
            'emitido_por' => 'integer',
            'emitido_en' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<ReimpresionComprobanteCaja, $this>
     */
    public function reimpresiones(): HasMany
    {
        return $this->hasMany(ReimpresionComprobanteCaja::class, 'comprobante_id')->orderBy('numero');
    }
}
