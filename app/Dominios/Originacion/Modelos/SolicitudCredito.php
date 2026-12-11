<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Models\User;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Solicitud de crédito. Producto, versión de producto, folio y cliente son inmutables
 * (trigger originacion_proteger_solicitud). El estado SOLO cambia vía MaquinaEstadosSolicitud.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int $cliente_id
 * @property int $persona_id
 * @property int|null $prospecto_id
 * @property int $producto_crediticio_id
 * @property int $version_producto_id
 * @property int $sucursal_id
 * @property int|null $nodo_id
 * @property int $ejecutivo_usuario_id
 * @property int|null $gestor_usuario_id
 * @property int|null $analista_usuario_id
 * @property int $capturado_por
 * @property int $promotor_usuario_id
 * @property int|null $coordinador_usuario_id
 * @property string $origen_credito
 * @property int|null $fuente_fondeo_id
 * @property int|null $grupo_id
 * @property int|null $ruta_id
 * @property string|null $medio_divulgacion
 * @property string|null $subestatus
 * @property BigDecimal $monto_solicitado
 * @property int $plazo
 * @property Frecuencia $frecuencia
 * @property int $periodos_gracia
 * @property string $destino
 * @property string|null $destino_detalle
 * @property string $canal
 * @property CarbonImmutable $fecha_solicitud
 * @property CarbonImmutable $fecha_desembolso_estimada
 * @property CarbonImmutable|null $fecha_primer_pago_estimada
 * @property EstadoSolicitud $estado
 * @property CarbonImmutable $estado_cambiado_en
 * @property string|null $instancia_aprobacion
 * @property int|null $aprobaciones_requeridas
 * @property int $ronda_aprobacion
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Cliente $cliente
 * @property-read Persona $persona
 * @property-read ProductoCrediticio $producto
 * @property-read VersionProducto $versionProducto
 * @property-read Sucursal $sucursal
 * @property-read NodoOperativo|null $nodo
 * @property-read CondicionesAprobadas|null $condicionesAprobadas
 * @property-read User $ejecutivo
 * @property-read User|null $gestor
 * @property-read User|null $analista
 * @property-read User $capturista
 * @property-read User $promotor
 * @property-read User|null $coordinador
 */
class SolicitudCredito extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'solicitudes_credito';

    /** El estado no es asignable masivamente: solo la máquina de estados lo cambia. */
    protected $guarded = ['id', 'uuid', 'empresa_id', 'folio', 'estado', 'estado_cambiado_en'];

    protected function casts(): array
    {
        return [
            'monto_solicitado' => CastDecimal::class.':2',
            'plazo' => 'integer',
            'periodos_gracia' => 'integer',
            'frecuencia' => Frecuencia::class,
            'estado' => EstadoSolicitud::class,
            'fecha_solicitud' => 'date',
            'fecha_desembolso_estimada' => 'date',
            'fecha_primer_pago_estimada' => 'date',
            'estado_cambiado_en' => 'datetime',
            'aprobaciones_requeridas' => 'integer',
            'ronda_aprobacion' => 'integer',
        ];
    }

    /** @return BelongsTo<Cliente, $this> */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /** @return BelongsTo<ProductoCrediticio, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(ProductoCrediticio::class, 'producto_crediticio_id');
    }

    /** @return BelongsTo<VersionProducto, $this> */
    public function versionProducto(): BelongsTo
    {
        return $this->belongsTo(VersionProducto::class, 'version_producto_id');
    }

    /** @return BelongsTo<Sucursal, $this> */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /** @return BelongsTo<NodoOperativo, $this> */
    public function nodo(): BelongsTo
    {
        return $this->belongsTo(NodoOperativo::class, 'nodo_id');
    }

    /** @return HasMany<EtiquetaSolicitud, $this> */
    public function etiquetas(): HasMany
    {
        return $this->hasMany(EtiquetaSolicitud::class, 'solicitud_credito_id')->orderBy('etiqueta');
    }

    /** @return HasMany<HistorialEstadoSolicitud, $this> */
    public function historial(): HasMany
    {
        return $this->hasMany(HistorialEstadoSolicitud::class, 'solicitud_credito_id');
    }

    /** @return HasMany<AvalSolicitud, $this> */
    public function avales(): HasMany
    {
        return $this->hasMany(AvalSolicitud::class, 'solicitud_credito_id');
    }

    /** @return HasMany<Garantia, $this> */
    public function garantias(): HasMany
    {
        return $this->hasMany(Garantia::class, 'solicitud_credito_id');
    }

    /** @return HasOne<EstudioSocioeconomico, $this> */
    public function estudio(): HasOne
    {
        return $this->hasOne(EstudioSocioeconomico::class, 'solicitud_credito_id');
    }

    /** @return HasMany<EvaluacionCrediticia, $this> */
    public function evaluaciones(): HasMany
    {
        return $this->hasMany(EvaluacionCrediticia::class, 'solicitud_credito_id');
    }

    /** @return HasMany<VisitaInvestigacion, $this> */
    public function visitas(): HasMany
    {
        return $this->hasMany(VisitaInvestigacion::class, 'solicitud_credito_id');
    }

    /** @return HasOne<Dictamen, $this> */
    public function dictamen(): HasOne
    {
        return $this->hasOne(Dictamen::class, 'solicitud_credito_id');
    }

    /** @return HasMany<AprobacionCredito, $this> */
    public function aprobaciones(): HasMany
    {
        return $this->hasMany(AprobacionCredito::class, 'solicitud_credito_id');
    }

    /** @return HasMany<Contrapropuesta, $this> */
    public function contrapropuestas(): HasMany
    {
        return $this->hasMany(Contrapropuesta::class, 'solicitud_credito_id');
    }

    /** @return HasMany<VerificacionSolicitud, $this> */
    public function verificaciones(): HasMany
    {
        return $this->hasMany(VerificacionSolicitud::class, 'solicitud_credito_id');
    }

    /** @return HasOne<CondicionesAprobadas, $this> */
    public function condicionesAprobadas(): HasOne
    {
        return $this->hasOne(CondicionesAprobadas::class, 'solicitud_credito_id');
    }

    /** @return HasMany<Contrato, $this> */
    public function contratos(): HasMany
    {
        return $this->hasMany(Contrato::class, 'solicitud_credito_id');
    }

    public function contratoVigente(): ?Contrato
    {
        /** @var Contrato|null */
        return $this->contratos()->where('estado', '<>', 'cancelado')->latest('id')->first();
    }

    public function evaluacionVigente(): ?EvaluacionCrediticia
    {
        /** @var EvaluacionCrediticia|null */
        return $this->evaluaciones()->orderByDesc('numero')->first();
    }

    /** @return BelongsTo<User, $this> */
    public function ejecutivo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ejecutivo_usuario_id');
    }

    /** @return BelongsTo<User, $this> */
    public function gestor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'gestor_usuario_id');
    }

    /** @return BelongsTo<User, $this> */
    public function analista(): BelongsTo
    {
        return $this->belongsTo(User::class, 'analista_usuario_id');
    }

    /** @return BelongsTo<User, $this> */
    public function capturista(): BelongsTo
    {
        return $this->belongsTo(User::class, 'capturado_por');
    }

    /** @return BelongsTo<User, $this> Clave de promotor visible (paridad Lendus). */
    public function promotor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'promotor_usuario_id');
    }

    /** @return BelongsTo<User, $this> */
    public function coordinador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinador_usuario_id');
    }

    /**
     * Usuarios que intervinieron en la originación (no pueden aprobar ni votar la solicitud).
     *
     * @return list<int>
     */
    public function participantes(): array
    {
        return array_values(array_unique(array_filter([
            $this->capturado_por,
            $this->ejecutivo_usuario_id,
            $this->gestor_usuario_id,
            $this->analista_usuario_id,
            $this->promotor_usuario_id,
            $this->coordinador_usuario_id,
        ])));
    }
}
