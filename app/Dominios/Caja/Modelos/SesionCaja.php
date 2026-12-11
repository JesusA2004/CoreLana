<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\EstadoSesionCaja;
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
 * Sesión formal de operación de una caja (turno). El saldo esperado SIEMPRE se deriva de
 * movimientos_caja; las columnas *_cierre son la foto inmutable del cierre.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $caja_id
 * @property string $folio
 * @property int|null $numero_ciclo NULL en sesiones de continuidad
 * @property int $usuario_id
 * @property int|null $dispositivo_id
 * @property EstadoSesionCaja $estado
 * @property bool $exclusiva_usuario
 * @property CarbonImmutable $fecha_operativa
 * @property string $moneda
 * @property BigDecimal $fondo_esperado
 * @property BigDecimal $fondo_contado
 * @property int|null $apertura_autorizada_por
 * @property CarbonImmutable $abierta_en
 * @property CarbonImmutable|null $en_corte_desde
 * @property CarbonImmutable|null $cerrada_en
 * @property int|null $cerrada_por
 * @property int|null $cierre_autorizado_por
 * @property BigDecimal|null $efectivo_esperado_cierre
 * @property BigDecimal|null $efectivo_contado_cierre
 * @property BigDecimal|null $diferencia_cierre
 * @property BigDecimal|null $efectivo_retenido
 * @property BigDecimal|null $efectivo_entregado
 * @property BigDecimal|null $efectivo_final_cierre
 * @property CarbonImmutable|null $pendiente_entrega_desde
 * @property CarbonImmutable|null $cancelada_en
 * @property string|null $motivo_cancelacion
 * @property int|null $corte_id
 * @property string|null $observaciones
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Caja $caja
 * @property-read User $usuario
 * @property bool $es_continuidad Sesión automática de continuidad (ADR 0006)
 * @property int|null $sesion_origen_id
 */
class SesionCaja extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'sesiones_caja';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['ubicacion_apertura'];

    protected function casts(): array
    {
        return [
            'es_continuidad' => 'boolean',
            'sesion_origen_id' => 'integer',
            'caja_id' => 'integer',
            'usuario_id' => 'integer',
            'dispositivo_id' => 'integer',
            'estado' => EstadoSesionCaja::class,
            'exclusiva_usuario' => 'boolean',
            'fecha_operativa' => 'immutable_date',
            'fondo_esperado' => CastDecimal::class.':2',
            'fondo_contado' => CastDecimal::class.':2',
            'apertura_autorizada_por' => 'integer',
            'abierta_en' => 'immutable_datetime',
            'en_corte_desde' => 'immutable_datetime',
            'cerrada_en' => 'immutable_datetime',
            'cerrada_por' => 'integer',
            'cierre_autorizado_por' => 'integer',
            'efectivo_esperado_cierre' => CastDecimal::class.':2',
            'efectivo_contado_cierre' => CastDecimal::class.':2',
            'diferencia_cierre' => CastDecimal::class.':2',
            'efectivo_retenido' => CastDecimal::class.':2',
            'efectivo_entregado' => CastDecimal::class.':2',
            'efectivo_final_cierre' => CastDecimal::class.':2',
            'pendiente_entrega_desde' => 'immutable_datetime',
            'numero_ciclo' => 'integer',
            'cancelada_en' => 'immutable_datetime',
            'corte_id' => 'integer',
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
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * @return HasMany<MovimientoCaja, $this>
     */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoCaja::class, 'sesion_id');
    }

    /**
     * @return HasMany<HistorialSesionCaja, $this>
     */
    public function historial(): HasMany
    {
        return $this->hasMany(HistorialSesionCaja::class, 'sesion_id')->orderBy('id');
    }

    /**
     * @return HasMany<ArqueoCaja, $this>
     */
    public function arqueos(): HasMany
    {
        return $this->hasMany(ArqueoCaja::class, 'sesion_id')->orderBy('id');
    }

    /**
     * @return HasMany<CorteCaja, $this>
     */
    public function cortes(): HasMany
    {
        return $this->hasMany(CorteCaja::class, 'sesion_id')->orderBy('numero');
    }
}
