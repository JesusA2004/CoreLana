<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Modelos;

use App\Dominios\Creditos\Modelos\Credito;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Relación origen → destino entre créditos (renovacion, reestructura, refinanciamiento, unificacion).
 * Inmutable salvo el registro único de la liquidación (monto_liquidado, movimiento, fecha).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_origen_id
 * @property int $credito_destino_id
 * @property string $tipo
 * @property int|null $solicitud_reestructura_id (null: renovación originada en Originación, liquidada por Desembolsos)
 * @property CarbonImmutable $fecha
 * @property BigDecimal $monto_cotizado
 * @property BigDecimal $monto_trasladado
 * @property BigDecimal|null $monto_liquidado
 * @property string|null $movimiento_liquidacion_uuid
 * @property CarbonImmutable|null $liquidado_en
 * @property CarbonImmutable|null $created_at
 * @property-read Credito $origen
 * @property-read Credito $destino
 */
class RelacionCredito extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'relaciones_creditos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';

        return [
            'fecha' => 'immutable_date',
            'monto_cotizado' => $dos, 'monto_trasladado' => $dos, 'monto_liquidado' => $dos,
            'liquidado_en' => 'immutable_datetime', 'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Credito, $this> */
    public function origen(): BelongsTo
    {
        return $this->belongsTo(Credito::class, 'credito_origen_id');
    }

    /** @return BelongsTo<Credito, $this> */
    public function destino(): BelongsTo
    {
        return $this->belongsTo(Credito::class, 'credito_destino_id');
    }
}
