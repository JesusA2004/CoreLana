<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Dominios\Creditos\Enums\ClaseTransaccion;
use App\Dominios\Creditos\Enums\TipoMovimientoCredito;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Movimiento INMUTABLE del libro del crédito (trigger corelana_prohibir_modificacion).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property TipoMovimientoCredito $tipo
 * @property ClaseTransaccion|null $clase_transaccion
 * @property string|null $operacion
 * @property BigDecimal $monto
 * @property BigDecimal $monto_aplicado
 * @property BigDecimal $excedente
 * @property string|null $estrategia_excedente
 * @property CarbonImmutable $fecha_valor
 * @property CarbonImmutable $registrado_en
 * @property int|null $corte_id
 * @property int|null $operado_por
 * @property int|null $caja_id
 * @property int|null $sesion_caja_id
 * @property int|null $ruta_id
 * @property int|null $cobertura_id
 * @property string $origen_tipo
 * @property string $origen_uuid
 * @property int|null $movimiento_reversado_id
 * @property string|null $motivo
 * @property int|null $autorizado_por
 * @property int|null $dias_atraso_contrato
 * @property array<string, mixed>|null $metadatos
 * @property-read Collection<int, DetalleMovimientoCredito> $detalles
 */
class MovimientoCredito extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'movimientos_credito';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';

        return [
            'tipo' => TipoMovimientoCredito::class, 'clase_transaccion' => ClaseTransaccion::class,
            'monto' => $dos, 'monto_aplicado' => $dos, 'excedente' => $dos,
            'fecha_valor' => 'date', 'registrado_en' => 'datetime', 'metadatos' => 'array',
            'dias_atraso_contrato' => 'integer',
        ];
    }

    /** @return HasMany<DetalleMovimientoCredito, $this> */
    public function detalles(): HasMany
    {
        return $this->hasMany(DetalleMovimientoCredito::class, 'movimiento_id')->orderBy('id');
    }
}
