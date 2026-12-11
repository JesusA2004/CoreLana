<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Dominios\Tesoreria\Enums\EstadoConciliacion;
use App\Dominios\Tesoreria\Enums\MetodoConciliacion;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Conciliación (grupo movimiento(s) ↔ operación(es)) o excepción (ambigüedad pendiente de decisión).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $cuenta_bancaria_id
 * @property EstadoConciliacion $estado
 * @property MetodoConciliacion $metodo
 * @property int|null $movimiento_bancario_id
 * @property string|null $motivo_excepcion
 * @property list<array<string, mixed>>|null $candidatos
 * @property BigDecimal $total_movimientos
 * @property BigDecimal $total_operaciones
 * @property int|null $conciliado_por
 * @property int|null $deshecha_por
 * @property CarbonImmutable|null $deshecha_en
 * @property string|null $motivo
 * @property int|null $resuelta_por_conciliacion_id
 * @property CarbonImmutable|null $created_at
 * @property-read Collection<int, PartidaConciliacion> $partidas
 * @property-read MovimientoBancario|null $movimientoBancario
 * @property-read CuentaBancaria $cuentaBancaria
 */
class ConciliacionBancaria extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'conciliaciones_bancarias';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoConciliacion::class,
            'metodo' => MetodoConciliacion::class,
            'candidatos' => 'array',
            'total_movimientos' => CastDecimal::class.':2',
            'total_operaciones' => CastDecimal::class.':2',
            'deshecha_en' => 'immutable_datetime',
            'movimiento_bancario_id' => 'integer',
        ];
    }

    /** @return HasMany<PartidaConciliacion, $this> */
    public function partidas(): HasMany
    {
        return $this->hasMany(PartidaConciliacion::class, 'conciliacion_id')->orderBy('id');
    }

    /** @return BelongsTo<MovimientoBancario, $this> */
    public function movimientoBancario(): BelongsTo
    {
        return $this->belongsTo(MovimientoBancario::class);
    }

    /** @return BelongsTo<CuentaBancaria, $this> */
    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class);
    }
}
