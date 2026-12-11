<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Modelos;

use App\Dominios\Cobranza\Enums\EstadoConvenio;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Convenio de pago ligero (no reestructura el crédito).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int $credito_id
 * @property int $persona_id
 * @property int $sucursal_id
 * @property BigDecimal $monto_total
 * @property int $numero_pagos
 * @property CarbonImmutable $fecha_inicio
 * @property int $dias_tolerancia
 * @property EstadoConvenio $estado
 * @property string $motivo
 * @property int $creado_por
 * @property int|null $autorizado_por
 * @property CarbonImmutable|null $autorizado_en
 * @property string|null $documento_uuid
 * @property CarbonImmutable|null $cumplido_en
 * @property CarbonImmutable|null $roto_en
 * @property int|null $cancelado_por
 * @property CarbonImmutable|null $cancelado_en
 * @property string|null $motivo_cancelacion
 * @property string|null $solicitud_reestructura_uuid
 * @property CarbonImmutable|null $escalado_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, PagoConvenio> $pagos
 */
class ConvenioPago extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'convenios_pago';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoConvenio::class,
            'monto_total' => CastDecimal::class.':2',
            'fecha_inicio' => 'date',
            'autorizado_en' => 'datetime', 'cumplido_en' => 'datetime', 'roto_en' => 'datetime',
            'cancelado_en' => 'datetime', 'escalado_en' => 'datetime',
            'numero_pagos' => 'integer', 'dias_tolerancia' => 'integer',
        ];
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $this->sucursal_id);
    }

    /** @return HasMany<PagoConvenio, $this> */
    public function pagos(): HasMany
    {
        return $this->hasMany(PagoConvenio::class, 'convenio_id')->orderBy('numero');
    }
}
