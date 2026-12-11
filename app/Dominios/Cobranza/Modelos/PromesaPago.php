<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Modelos;

use App\Dominios\Cobranza\Enums\EstadoPromesa;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Promesa de pago. Ventana que cuenta: [fecha_registro, fecha_compromiso + dias_tolerancia].
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $persona_id
 * @property int|null $gestion_id
 * @property int|null $cuota_id
 * @property int $sucursal_id
 * @property BigDecimal $monto
 * @property CarbonImmutable $fecha_registro
 * @property CarbonImmutable $fecha_compromiso
 * @property int $dias_tolerancia
 * @property EstadoPromesa $estado
 * @property BigDecimal $monto_pagado
 * @property string $canal
 * @property string|null $comentario
 * @property int $registrada_por
 * @property bool $offline
 * @property string|null $uuid_cliente
 * @property CarbonImmutable|null $evaluada_en
 * @property int|null $cancelada_por
 * @property string|null $motivo_cancelacion
 * @property CarbonImmutable|null $recordatorio_enviado_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PromesaPago extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'promesas_pago';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';

        return [
            'estado' => EstadoPromesa::class,
            'monto' => $dos, 'monto_pagado' => $dos,
            'fecha_registro' => 'date', 'fecha_compromiso' => 'date',
            'evaluada_en' => 'datetime', 'recordatorio_enviado_en' => 'datetime',
            'dias_tolerancia' => 'integer', 'offline' => 'boolean',
        ];
    }

    public function fechaLimite(): CarbonImmutable
    {
        return $this->fecha_compromiso->addDays($this->dias_tolerancia);
    }
}
