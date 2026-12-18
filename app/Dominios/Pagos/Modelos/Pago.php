<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Pagos\Enums\CanalPago;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Pago recibido (caja, campo, banco, nómina, app). Columnas financieras inmutables (trigger
 * pagos_proteger); el estado sigue EstadoPago.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int|null $credito_id
 * @property string|null $numero_contrato_capturado
 * @property int|null $persona_id
 * @property int|null $sucursal_id
 * @property BigDecimal $monto
 * @property string $moneda
 * @property int $medio_pago_id
 * @property string $operacion
 * @property string $clase_transaccion
 * @property string $estrategia_excedente
 * @property CarbonImmutable $fecha_valor
 * @property CarbonImmutable $registrado_en
 * @property CarbonImmutable|null $capturado_en
 * @property CanalPago $canal
 * @property string|null $origen_offline_uuid
 * @property int|null $dispositivo_id
 * @property string|null $folio_ticket
 * @property int|null $caja_id
 * @property int|null $sesion_caja_id
 * @property int|null $movimiento_caja_id
 * @property int|null $cuenta_bancaria_id
 * @property int|null $movimiento_bancario_id
 * @property string|null $referencia
 * @property string|null $referencia_externa
 * @property int|null $operado_por
 * @property int|null $ruta_id
 * @property int|null $cobertura_id
 * @property int|null $gestor_vigente_id
 * @property int|null $gestor_operativo_id
 * @property EstadoPago $estado
 * @property bool $extemporaneo
 * @property int|null $corte_id
 * @property BigDecimal|null $monto_aplicado
 * @property BigDecimal|null $excedente
 * @property BigDecimal|null $saldo_a_favor
 * @property BigDecimal|null $saldo_anterior
 * @property BigDecimal|null $saldo_posterior
 * @property int|null $dias_atraso_contrato
 * @property string|null $movimiento_credito_uuid
 * @property string|null $poliza_uuid
 * @property list<array{codigo: string, mensaje: string}> $observaciones
 * @property int|null $importacion_id
 * @property int|null $fila_importacion
 * @property CarbonImmutable|null $aplicado_en
 * @property int|null $aplicado_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Credito|null $credito
 * @property-read MedioPago $medio
 * @property-read Recibo|null $recibo
 */
class Pago extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'pagos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $attributes = ['observaciones' => '[]'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';

        return [
            'monto' => $dos,
            'monto_aplicado' => $dos,
            'excedente' => $dos,
            'saldo_a_favor' => $dos,
            'saldo_anterior' => $dos,
            'saldo_posterior' => $dos,
            'fecha_valor' => 'immutable_date',
            'registrado_en' => 'immutable_datetime',
            'capturado_en' => 'immutable_datetime',
            'aplicado_en' => 'immutable_datetime',
            'canal' => CanalPago::class,
            'estado' => EstadoPago::class,
            'extemporaneo' => 'boolean',
            'observaciones' => 'array',
            'credito_id' => 'integer',
            'persona_id' => 'integer',
            'sucursal_id' => 'integer',
            'medio_pago_id' => 'integer',
            'caja_id' => 'integer',
            'sesion_caja_id' => 'integer',
            'movimiento_caja_id' => 'integer',
            'cuenta_bancaria_id' => 'integer',
            'movimiento_bancario_id' => 'integer',
            'operado_por' => 'integer',
            'ruta_id' => 'integer',
            'cobertura_id' => 'integer',
            'gestor_vigente_id' => 'integer',
            'gestor_operativo_id' => 'integer',
            'corte_id' => 'integer',
            'dias_atraso_contrato' => 'integer',
        ];
    }

    /** @return BelongsTo<Credito, $this> */
    public function credito(): BelongsTo
    {
        return $this->belongsTo(Credito::class);
    }

    /** @return BelongsTo<MedioPago, $this> */
    public function medio(): BelongsTo
    {
        return $this->belongsTo(MedioPago::class, 'medio_pago_id');
    }

    /** @return HasOne<Recibo, $this> */
    public function recibo(): HasOne
    {
        return $this->hasOne(Recibo::class);
    }

    /** @return HasMany<AplicacionPago, $this> */
    public function aplicaciones(): HasMany
    {
        return $this->hasMany(AplicacionPago::class);
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $this->sucursal_id, cajaId: $this->caja_id);
    }
}
