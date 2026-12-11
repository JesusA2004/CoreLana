<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Modelos;

use App\Dominios\Fondeo\Enums\EstadoLineaFondeo;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Database\Factories\Fondeo\LineaFondeoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Línea de crédito/fondeo otorgada por una fuente. `monto_disponible` es una columna GENERADA
 * (autorizado − dispuesto [+ amortizado si es revolvente]) protegida por CHECK ≥ 0: nunca se asigna.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $fuente_fondeo_id
 * @property string $folio
 * @property string|null $contrato
 * @property string $moneda
 * @property bool $revolvente
 * @property BigDecimal $monto_autorizado
 * @property BigDecimal $monto_dispuesto
 * @property BigDecimal $monto_amortizado
 * @property-read BigDecimal $monto_disponible
 * @property BigDecimal|null $tasa_anual
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable $vigente_hasta
 * @property EstadoLineaFondeo $estado
 * @property int|null $creado_por
 * @property-read FuenteFondeo $fuente
 */
class LineaFondeo extends Model
{
    /** @use HasFactory<LineaFondeoFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'lineas_fondeo';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'monto_disponible'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoLineaFondeo::class,
            'revolvente' => 'boolean',
            'monto_autorizado' => CastDecimal::class.':2',
            'monto_dispuesto' => CastDecimal::class.':2',
            'monto_amortizado' => CastDecimal::class.':2',
            'monto_disponible' => CastDecimal::class.':2',
            'tasa_anual' => CastDecimal::class.':12',
            'vigente_desde' => 'immutable_date',
            'vigente_hasta' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<FuenteFondeo, $this> */
    public function fuente(): BelongsTo
    {
        return $this->belongsTo(FuenteFondeo::class, 'fuente_fondeo_id');
    }

    /** @return HasMany<DisposicionFondeo, $this> */
    public function disposiciones(): HasMany
    {
        return $this->hasMany(DisposicionFondeo::class);
    }

    public function vigenteEn(CarbonImmutable $fecha): bool
    {
        return $fecha->greaterThanOrEqualTo($this->vigente_desde) && $fecha->lessThanOrEqualTo($this->vigente_hasta);
    }

    protected static function newFactory(): LineaFondeoFactory
    {
        return LineaFondeoFactory::new();
    }
}
