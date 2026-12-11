<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Dominios\Pagos\Enums\EstadoReversoPago;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Solicitud y ejecución del reverso de un pago (autorización dual: autoriza ≠ solicita).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $pago_id
 * @property string|null $folio
 * @property BigDecimal $monto
 * @property string $motivo
 * @property EstadoReversoPago $estado
 * @property int $solicitado_por
 * @property CarbonImmutable $solicitado_en
 * @property int|null $autorizado_por
 * @property CarbonImmutable|null $autorizado_en
 * @property int|null $rechazado_por
 * @property string|null $motivo_rechazo
 * @property string|null $movimiento_credito_uuid
 * @property int|null $movimiento_caja_id
 * @property CarbonImmutable|null $registrado_en
 * @property int|null $corte_id
 * @property list<array{codigo: string, mensaje: string}> $observaciones
 * @property-read Pago $pago
 */
class ReversoPago extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'reversos_pago';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $attributes = ['observaciones' => '[]'];

    protected function casts(): array
    {
        return [
            'monto' => CastDecimal::class.':2',
            'estado' => EstadoReversoPago::class,
            'solicitado_en' => 'immutable_datetime',
            'autorizado_en' => 'immutable_datetime',
            'registrado_en' => 'immutable_datetime',
            'observaciones' => 'array',
            'pago_id' => 'integer',
            'solicitado_por' => 'integer',
            'autorizado_por' => 'integer',
        ];
    }

    /** @return BelongsTo<Pago, $this> */
    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }
}
