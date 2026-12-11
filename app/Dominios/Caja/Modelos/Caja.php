<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\EstadoCaja;
use App\Dominios\Caja\Enums\ModalidadCaja;
use App\Dominios\Caja\Enums\TipoCaja;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Models\User;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Database\Factories\Caja\CajaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Caja / punto de operación de efectivo.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $codigo
 * @property string $nombre
 * @property TipoCaja $tipo
 * @property int $sucursal_id
 * @property int|null $nodo_operativo_id
 * @property int|null $responsable_usuario_id
 * @property string $moneda
 * @property BigDecimal|null $limite_efectivo
 * @property BigDecimal $fondo_fijo
 * @property BigDecimal $tolerancia_diferencia
 * @property bool $permite_desembolsos
 * @property bool $permite_pagos
 * @property bool $una_sesion_por_usuario
 * @property bool $requiere_dispositivo_autorizado
 * @property string $cuenta_contable_efectivo
 * @property ModalidadCaja $modalidad
 * @property bool $conserva_fondo_fijo
 * @property bool $requiere_ciclo_diario
 * @property int|null $sesion_vigente_id
 * @property string|null $ultimo_evento_ciclo apertura | cierre
 * @property int $ultimo_numero_ciclo
 * @property EstadoCaja $estado
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Sucursal $sucursal
 * @property-read NodoOperativo|null $nodo
 * @property-read User|null $responsable
 * @property bool $es_provisional Caja provisional creada al cobrar sin caja (ADR 0006)
 */
class Caja extends Model
{
    /** @use HasFactory<CajaFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'cajas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'es_provisional' => 'boolean',
            'tipo' => TipoCaja::class,
            'estado' => EstadoCaja::class,
            'sucursal_id' => 'integer',
            'nodo_operativo_id' => 'integer',
            'responsable_usuario_id' => 'integer',
            'limite_efectivo' => CastDecimal::class.':2',
            'fondo_fijo' => CastDecimal::class.':2',
            'tolerancia_diferencia' => CastDecimal::class.':2',
            'permite_desembolsos' => 'boolean',
            'permite_pagos' => 'boolean',
            'una_sesion_por_usuario' => 'boolean',
            'requiere_dispositivo_autorizado' => 'boolean',
            'modalidad' => ModalidadCaja::class,
            'conserva_fondo_fijo' => 'boolean',
            'requiere_ciclo_diario' => 'boolean',
            'sesion_vigente_id' => 'integer',
            'ultimo_numero_ciclo' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** Ámbito organizacional completo de la caja para el Autorizador. */
    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion(
            empresaId: $this->empresa_id,
            sucursalId: $this->sucursal_id,
            nodoId: $this->nodo_operativo_id,
            cajaId: $this->id,
        );
    }

    /**
     * @return BelongsTo<Sucursal, $this>
     */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /**
     * @return BelongsTo<NodoOperativo, $this>
     */
    public function nodo(): BelongsTo
    {
        return $this->belongsTo(NodoOperativo::class, 'nodo_operativo_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_usuario_id');
    }

    /**
     * @return HasMany<DispositivoCaja, $this>
     */
    public function dispositivosAutorizados(): HasMany
    {
        return $this->hasMany(DispositivoCaja::class);
    }

    /** Bóveda (o caja de custodia): recibe entregas de efectivo. */
    public function esBoveda(): bool
    {
        return $this->tipo === TipoCaja::Boveda;
    }

    /** ¿El ciclo de la caja está abierto (apertura sin cierre)? */
    public function cicloAbierto(): bool
    {
        return $this->ultimo_evento_ciclo === 'apertura';
    }

    /**
     * @return HasMany<AsignacionCaja, $this>
     */
    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionCaja::class)->orderBy('id');
    }

    /**
     * @return HasMany<SesionCaja, $this>
     */
    public function sesiones(): HasMany
    {
        return $this->hasMany(SesionCaja::class);
    }

    protected static function newFactory(): CajaFactory
    {
        return CajaFactory::new();
    }
}
