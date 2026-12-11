<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Modelos;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Enums\TipoReestructura;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Solicitud de reestructura / renovación / refinanciamiento / unificación / condonación / castigo.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property TipoReestructura $tipo
 * @property EstadoSolicitudReestructura $estado
 * @property int $persona_id
 * @property int $credito_principal_id
 * @property int $sucursal_id
 * @property string $motivo
 * @property CarbonImmutable $fecha_efectiva
 * @property int|null $nuevo_plazo
 * @property Frecuencia|null $nueva_frecuencia
 * @property BigDecimal|null $nueva_tasa_anual
 * @property CarbonImmutable|null $fecha_primer_pago
 * @property bool $capitalizar_intereses
 * @property bool $capitalizar_moratorios
 * @property BigDecimal $dinero_nuevo
 * @property BigDecimal|null $monto_condonacion
 * @property list<string>|null $categorias_condonacion
 * @property BigDecimal $monto_no_reservado
 * @property array<string, mixed>|null $evaluacion
 * @property int|null $simulacion_vigente_id
 * @property int $autorizaciones_requeridas
 * @property int|null $credito_nuevo_id
 * @property array<string, mixed>|null $resultado
 * @property int $solicitado_por
 * @property int|null $aplicado_por
 * @property CarbonImmutable|null $aplicado_en
 * @property string|null $motivo_cierre
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Persona $persona
 * @property-read Credito $creditoPrincipal
 * @property-read Credito|null $creditoNuevo
 * @property-read SimulacionReestructura|null $simulacionVigente
 * @property-read Collection<int, Credito> $creditos
 * @property-read Collection<int, AutorizacionReestructura> $autorizaciones
 */
class SolicitudReestructura extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'solicitudes_reestructura';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';

        return [
            'tipo' => TipoReestructura::class,
            'estado' => EstadoSolicitudReestructura::class,
            'nueva_frecuencia' => Frecuencia::class,
            'nueva_tasa_anual' => CastDecimal::class.':12',
            'dinero_nuevo' => $dos, 'monto_condonacion' => $dos, 'monto_no_reservado' => $dos,
            'fecha_efectiva' => 'immutable_date', 'fecha_primer_pago' => 'immutable_date',
            'capitalizar_intereses' => 'boolean', 'capitalizar_moratorios' => 'boolean',
            'categorias_condonacion' => 'array', 'evaluacion' => 'array', 'resultado' => 'array',
            'nuevo_plazo' => 'integer', 'autorizaciones_requeridas' => 'integer',
            'aplicado_en' => 'immutable_datetime',
        ];
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $this->sucursal_id);
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }

    /** @return BelongsTo<Credito, $this> */
    public function creditoPrincipal(): BelongsTo
    {
        return $this->belongsTo(Credito::class, 'credito_principal_id');
    }

    /** @return BelongsTo<Credito, $this> */
    public function creditoNuevo(): BelongsTo
    {
        return $this->belongsTo(Credito::class, 'credito_nuevo_id');
    }

    /** @return BelongsTo<SimulacionReestructura, $this> */
    public function simulacionVigente(): BelongsTo
    {
        return $this->belongsTo(SimulacionReestructura::class, 'simulacion_vigente_id');
    }

    /** @return BelongsToMany<Credito, $this> */
    public function creditos(): BelongsToMany
    {
        return $this->belongsToMany(Credito::class, 'solicitudes_reestructura_creditos', 'solicitud_reestructura_id', 'credito_id')
            ->orderBy('solicitudes_reestructura_creditos.orden');
    }

    /** @return HasMany<AutorizacionReestructura, $this> */
    public function autorizaciones(): HasMany
    {
        return $this->hasMany(AutorizacionReestructura::class, 'solicitud_reestructura_id');
    }

    /** @return HasMany<HistorialEstadoReestructura, $this> */
    public function historial(): HasMany
    {
        return $this->hasMany(HistorialEstadoReestructura::class, 'solicitud_reestructura_id')->orderBy('id');
    }

    /** Monto contra el que se verifica el límite de autorización. */
    public function montoAutorizacion(): BigDecimal
    {
        return match ($this->tipo) {
            TipoReestructura::Condonacion => $this->monto_condonacion ?? BigDecimal::zero(),
            default => $this->simulacionVigente !== null ? $this->simulacionVigente->total_liquidacion->plus($this->dinero_nuevo) : $this->dinero_nuevo,
        };
    }
}
