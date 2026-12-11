<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Dominios\Tesoreria\Enums\EstadoTraslado;
use App\Dominios\Tesoreria\Enums\MedioTraslado;
use App\Dominios\Tesoreria\Enums\TipoTraslado;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Base común de fondeos y remesas (misma máquina de estados y columnas de flujo).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int|null $destino_cuenta_bancaria_id
 * @property BigDecimal $monto
 * @property string $moneda
 * @property MedioTraslado $medio
 * @property EstadoTraslado $estado
 * @property bool $requiere_dual
 * @property string|null $concepto
 * @property string|null $referencia
 * @property CarbonImmutable|null $fecha_valor
 * @property array<string, mixed>|null $evidencia
 * @property int $solicitado_por
 * @property int|null $primer_autorizador_id
 * @property CarbonImmutable|null $primera_autorizacion_en
 * @property int|null $autorizado_por
 * @property CarbonImmutable|null $autorizado_en
 * @property int|null $enviado_por
 * @property CarbonImmutable|null $enviado_en
 * @property int|null $recibido_por
 * @property CarbonImmutable|null $recibido_en
 * @property int|null $rechazado_por
 * @property int|null $cancelado_por
 * @property CarbonImmutable|null $finalizado_en
 * @property string|null $motivo
 * @property CarbonImmutable|null $created_at
 * @property-read CuentaBancaria|null $cuentaDestino
 */
abstract class TrasladoTesoreria extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $attributes = ['moneda' => 'MXN', 'estado' => 'solicitado', 'requiere_dual' => false];

    abstract public function tipoTraslado(): TipoTraslado;

    /** Sucursal del traslado (destino del fondeo u origen de la remesa) para el ámbito de autorización. */
    abstract public function sucursalAmbito(): ?int;

    protected function casts(): array
    {
        return [
            'monto' => CastDecimal::class.':2',
            'medio' => MedioTraslado::class,
            'estado' => EstadoTraslado::class,
            'requiere_dual' => 'boolean',
            'fecha_valor' => 'immutable_date',
            'evidencia' => 'array',
            'primera_autorizacion_en' => 'immutable_datetime',
            'autorizado_en' => 'immutable_datetime',
            'enviado_en' => 'immutable_datetime',
            'recibido_en' => 'immutable_datetime',
            'finalizado_en' => 'immutable_datetime',
            'destino_cuenta_bancaria_id' => 'integer',
            'solicitado_por' => 'integer',
            'primer_autorizador_id' => 'integer',
            'autorizado_por' => 'integer',
            'enviado_por' => 'integer',
        ];
    }

    /** @return BelongsTo<CuentaBancaria, $this> */
    public function cuentaDestino(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class, 'destino_cuenta_bancaria_id');
    }

    /** @return HasMany<HistorialTraslado, $this> */
    public function historial(): HasMany
    {
        return $this->hasMany(HistorialTraslado::class, 'traslado_id')
            ->where('traslado_tipo', $this->tipoTraslado()->value)
            ->orderBy('id');
    }
}
