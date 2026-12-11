<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Recibo oficial (inmutable; solo se registra una vez su PDF). `datos` es la fotografía de lo
 * impreso: el PDF y las reimpresiones se generan siempre desde ella.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $pago_id
 * @property string $folio
 * @property int $version
 * @property BigDecimal $monto
 * @property array<string, mixed> $datos
 * @property CarbonImmutable $emitido_en
 * @property int|null $emitido_por
 * @property string|null $pdf_disco
 * @property string|null $pdf_ruta
 * @property string|null $pdf_sha256
 * @property CarbonImmutable|null $pdf_generado_en
 * @property-read Pago $pago
 */
class Recibo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'recibos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'monto' => CastDecimal::class.':2',
            'datos' => 'array',
            'emitido_en' => 'immutable_datetime',
            'pdf_generado_en' => 'immutable_datetime',
            'version' => 'integer',
            'pago_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Pago, $this> */
    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }

    /** @return HasMany<ReimpresionRecibo, $this> */
    public function reimpresiones(): HasMany
    {
        return $this->hasMany(ReimpresionRecibo::class);
    }
}
