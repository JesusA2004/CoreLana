<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\DestinoEntrega;
use App\Dominios\Caja\Enums\EstadoEntregaEfectivo;
use App\Models\User;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Entrega del efectivo de cierre de una sesión a una coordinadora (custodia en bóveda).
 * Recibida o rechazada es inmutable, salvo registrar una vez su destino (trigger caja_validar_entrega).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int $sesion_id
 * @property int $caja_id
 * @property int $entregado_por
 * @property int $recibido_por
 * @property BigDecimal $monto
 * @property string $moneda
 * @property EstadoEntregaEfectivo $estado
 * @property CarbonImmutable $registrada_en
 * @property BigDecimal|null $monto_recibido
 * @property BigDecimal|null $diferencia_recepcion
 * @property int|null $diferencia_id
 * @property CarbonImmutable|null $recibida_en
 * @property CarbonImmutable|null $rechazada_en
 * @property string|null $motivo_rechazo
 * @property int|null $caja_resguardo_id
 * @property int|null $sesion_resguardo_id
 * @property int|null $movimiento_salida_id
 * @property int|null $movimiento_entrada_id
 * @property int|null $poliza_id
 * @property DestinoEntrega $destino
 * @property string|null $destino_referencia_uuid
 * @property CarbonImmutable|null $destino_registrado_en
 * @property CarbonImmutable|null $alerta_pendiente_en
 * @property string|null $observaciones
 * @property-read Caja $caja
 * @property-read SesionCaja $sesion
 * @property-read User $entregador
 * @property-read User $receptor
 */
class EntregaEfectivo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'entregas_efectivo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'sesion_id' => 'integer',
            'caja_id' => 'integer',
            'entregado_por' => 'integer',
            'recibido_por' => 'integer',
            'monto' => CastDecimal::class.':2',
            'estado' => EstadoEntregaEfectivo::class,
            'registrada_en' => 'immutable_datetime',
            'monto_recibido' => CastDecimal::class.':2',
            'diferencia_recepcion' => CastDecimal::class.':2',
            'diferencia_id' => 'integer',
            'recibida_en' => 'immutable_datetime',
            'rechazada_en' => 'immutable_datetime',
            'caja_resguardo_id' => 'integer',
            'sesion_resguardo_id' => 'integer',
            'movimiento_salida_id' => 'integer',
            'movimiento_entrada_id' => 'integer',
            'poliza_id' => 'integer',
            'destino' => DestinoEntrega::class,
            'destino_registrado_en' => 'immutable_datetime',
            'alerta_pendiente_en' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Caja, $this>
     */
    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class);
    }

    /**
     * @return BelongsTo<SesionCaja, $this>
     */
    public function sesion(): BelongsTo
    {
        return $this->belongsTo(SesionCaja::class, 'sesion_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function entregador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entregado_por');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receptor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recibido_por');
    }

    /**
     * @return HasMany<EntregaDenominacion, $this>
     */
    public function denominaciones(): HasMany
    {
        return $this->hasMany(EntregaDenominacion::class, 'entrega_id')->orderBy('id');
    }
}
