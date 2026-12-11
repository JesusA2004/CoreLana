<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\EstadoTransferenciaCaja;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Transferencia de efectivo entre cajas en dos fases (enviada → recibida | rechazada).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int $caja_origen_id
 * @property int $caja_destino_id
 * @property int $sesion_origen_id
 * @property int|null $sesion_destino_id
 * @property BigDecimal $monto
 * @property string $moneda
 * @property EstadoTransferenciaCaja $estado
 * @property string|null $concepto
 * @property int $enviada_por
 * @property CarbonImmutable $enviada_en
 * @property int|null $recibida_por
 * @property CarbonImmutable|null $recibida_en
 * @property int|null $rechazada_por
 * @property CarbonImmutable|null $rechazada_en
 * @property string|null $motivo_rechazo
 * @property int $movimiento_salida_id
 * @property int|null $movimiento_entrada_id
 * @property int|null $movimiento_devolucion_id
 * @property int|null $poliza_id
 * @property-read Caja $cajaOrigen
 * @property-read Caja $cajaDestino
 */
class TransferenciaCaja extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'transferencias_caja';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'caja_origen_id' => 'integer',
            'caja_destino_id' => 'integer',
            'sesion_origen_id' => 'integer',
            'sesion_destino_id' => 'integer',
            'monto' => CastDecimal::class.':2',
            'estado' => EstadoTransferenciaCaja::class,
            'enviada_por' => 'integer',
            'enviada_en' => 'immutable_datetime',
            'recibida_por' => 'integer',
            'recibida_en' => 'immutable_datetime',
            'rechazada_por' => 'integer',
            'rechazada_en' => 'immutable_datetime',
            'movimiento_salida_id' => 'integer',
            'movimiento_entrada_id' => 'integer',
            'movimiento_devolucion_id' => 'integer',
            'poliza_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Caja, $this>
     */
    public function cajaOrigen(): BelongsTo
    {
        return $this->belongsTo(Caja::class, 'caja_origen_id');
    }

    /**
     * @return BelongsTo<Caja, $this>
     */
    public function cajaDestino(): BelongsTo
    {
        return $this->belongsTo(Caja::class, 'caja_destino_id');
    }
}
