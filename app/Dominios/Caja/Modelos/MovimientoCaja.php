<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\NaturalezaMovimiento;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Movimiento de caja INMUTABLE (trigger corelana_prohibir_modificacion). Una corrección es un
 * nuevo movimiento `reverso` con movimiento_revertido_id = original.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $sesion_id
 * @property int $caja_id
 * @property TipoMovimientoCaja $tipo
 * @property NaturalezaMovimiento $naturaleza
 * @property MedioCaja $medio
 * @property BigDecimal $monto
 * @property string $moneda
 * @property string|null $origen_tipo
 * @property string|null $origen_uuid
 * @property CarbonImmutable $fecha_valor
 * @property CarbonImmutable $registrado_en
 * @property int $usuario_id
 * @property int|null $autorizado_por
 * @property int|null $movimiento_revertido_id
 * @property string|null $concepto
 * @property string|null $cuenta_contrapartida
 * @property int|null $corte_id
 * @property int|null $ruta_id Ruta cobrada (dominio Rutas)
 * @property int|null $cobertura_id Cobertura de ruta por gestor volante (dominio Rutas)
 * @property array<string, mixed>|null $metadatos
 * @property-read SesionCaja $sesion
 * @property-read MovimientoCaja|null $revertido
 * @property-read MovimientoCaja|null $reverso
 */
class MovimientoCaja extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'movimientos_caja';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    public static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los movimientos de caja son inmutables: registre un reverso.'));
        static::deleting(fn () => throw new LogicException('Los movimientos de caja son inmutables: registre un reverso.'));
    }

    protected function casts(): array
    {
        return [
            'sesion_id' => 'integer',
            'caja_id' => 'integer',
            'tipo' => TipoMovimientoCaja::class,
            'naturaleza' => NaturalezaMovimiento::class,
            'medio' => MedioCaja::class,
            'monto' => CastDecimal::class.':2',
            'fecha_valor' => 'immutable_date',
            'registrado_en' => 'immutable_datetime',
            'usuario_id' => 'integer',
            'autorizado_por' => 'integer',
            'movimiento_revertido_id' => 'integer',
            'corte_id' => 'integer',
            'ruta_id' => 'integer',
            'cobertura_id' => 'integer',
            'metadatos' => 'array',
        ];
    }

    /** Monto con signo (+ entrada, − salida). */
    public function montoConSigno(): BigDecimal
    {
        return $this->naturaleza === NaturalezaMovimiento::Entrada ? $this->monto : $this->monto->negated();
    }

    /**
     * @return BelongsTo<SesionCaja, $this>
     */
    public function sesion(): BelongsTo
    {
        return $this->belongsTo(SesionCaja::class, 'sesion_id');
    }

    /**
     * @return BelongsTo<MovimientoCaja, $this>
     */
    public function revertido(): BelongsTo
    {
        return $this->belongsTo(self::class, 'movimiento_revertido_id');
    }

    /**
     * @return HasOne<MovimientoCaja, $this>
     */
    public function reverso(): HasOne
    {
        return $this->hasOne(self::class, 'movimiento_revertido_id');
    }
}
