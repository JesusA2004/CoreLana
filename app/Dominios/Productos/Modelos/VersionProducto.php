<?php

namespace App\Dominios\Productos\Modelos;

use App\Dominios\MotorFinanciero\Enums\AjusteDiaInhabil;
use App\Dominios\MotorFinanciero\Enums\BaseMoratorio;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\EstrategiaPrelacion;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Enums\TipoGracia;
use App\Dominios\MotorFinanciero\Enums\TratamientoInteresGracia;
use App\Dominios\Productos\Enums\AjusteRedondeo;
use App\Dominios\Productos\Enums\EstadoVersion;
use App\Dominios\Productos\Enums\ModoRedondeo;
use App\Dominios\Productos\Enums\PuntoRedondeo;
use App\Dominios\Productos\Enums\TipoMoratorio;
use App\Dominios\Productos\Soporte\CastArregloPg;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Database\Factories\VersionProductoFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Versión de la configuración financiera de un producto.
 *
 * INMUTABLE una vez publicada (trigger productos_proteger_version + hijos con
 * productos_proteger_hijo_version). Los créditos referencian el id de la versión con la
 * que se originaron; publicar una versión nueva nunca altera las anteriores.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $producto_crediticio_id
 * @property int $numero_version
 * @property EstadoVersion $estado
 * @property int|null $version_origen_id
 * @property Carbon|null $vigente_desde
 * @property Carbon|null $vigente_hasta
 * @property string $moneda
 * @property BigDecimal|null $monto_minimo
 * @property BigDecimal|null $monto_maximo
 * @property int|null $plazo_minimo
 * @property int|null $plazo_maximo
 * @property list<string> $frecuencias
 * @property MetodoAmortizacion|null $metodo_amortizacion
 * @property ConvencionDias|null $convencion_dias
 * @property BigDecimal|null $tasa_base_anual
 * @property TipoMoratorio|null $tipo_moratorio
 * @property BigDecimal|null $tasa_moratoria_anual
 * @property BigDecimal|null $factor_moratorio
 * @property BaseMoratorio $base_moratorio
 * @property BigDecimal $iva_tasa
 * @property bool $iva_sobre_interes
 * @property bool $iva_sobre_comisiones
 * @property bool $iva_sobre_moratorios
 * @property bool $cuota_incluye_iva
 * @property ModoRedondeo $modo_redondeo
 * @property int $escala_redondeo
 * @property PuntoRedondeo $punto_redondeo
 * @property AjusteRedondeo $ajuste_diferencia_redondeo
 * @property list<string> $orden_prelacion
 * @property EstrategiaPrelacion $estrategia_prelacion
 * @property int $tolerancia_dias_moratorio
 * @property int $dias_gracia_primer_pago_max
 * @property int $periodos_gracia_max
 * @property TipoGracia|null $tipo_gracia
 * @property TratamientoInteresGracia $tratamiento_interes_gracia
 * @property int|null $calendario_operativo_id
 * @property AjusteDiaInhabil $ajuste_dia_inhabil
 * @property string|null $notas
 * @property int|null $publicacion_solicitada_por
 * @property Carbon|null $publicacion_solicitada_en
 * @property int|null $publicada_por
 * @property int|null $aprobada_por
 * @property Carbon|null $publicada_en
 * @property int|null $retirada_por
 * @property Carbon|null $retirada_en
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ProductoCrediticio $producto
 * @property-read PoliticaProducto|null $politica
 * @property-read CalendarioOperativo|null $calendario
 * @property-read Collection<int, ReglaTasa> $reglasTasa
 * @property-read Collection<int, CargoProducto> $cargos
 * @property-read Collection<int, SeguroProducto> $seguros
 * @property-read Collection<int, NivelAutorizacionProducto> $nivelesAutorizacion
 */
class VersionProducto extends Model
{
    /** @use HasFactory<VersionProductoFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'versiones_producto';

    /**
     * Campos de configuración editables mientras la versión es borrador (se clonan al crear
     * una versión nueva). Los de flujo (estado, publicación, retiro) solo los asignan las acciones.
     */
    public const CAMPOS_CONFIGURACION = [
        'moneda', 'monto_minimo', 'monto_maximo', 'plazo_minimo', 'plazo_maximo', 'frecuencias',
        'metodo_amortizacion', 'convencion_dias', 'tasa_base_anual', 'tipo_moratorio',
        'tasa_moratoria_anual', 'factor_moratorio', 'base_moratorio', 'iva_tasa', 'iva_sobre_interes',
        'iva_sobre_comisiones', 'iva_sobre_moratorios', 'cuota_incluye_iva', 'modo_redondeo',
        'escala_redondeo', 'punto_redondeo', 'ajuste_diferencia_redondeo', 'orden_prelacion',
        'estrategia_prelacion', 'tolerancia_dias_moratorio', 'dias_gracia_primer_pago_max',
        'periodos_gracia_max', 'tipo_gracia', 'tratamiento_interes_gracia', 'calendario_operativo_id',
        'ajuste_dia_inhabil', 'notas',
    ];

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    /**
     * Precisión de microsegundos: la vigencia [vigente_desde, vigente_hasta) de versiones
     * sucesivas no debe colapsar a un rango vacío si se publican en el mismo segundo.
     */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected function casts(): array
    {
        return [
            'estado' => EstadoVersion::class,
            'vigente_desde' => 'datetime',
            'vigente_hasta' => 'datetime',
            'publicacion_solicitada_en' => 'datetime',
            'publicada_en' => 'datetime',
            'retirada_en' => 'datetime',
            'monto_minimo' => CastDecimal::class.':2',
            'monto_maximo' => CastDecimal::class.':2',
            'plazo_minimo' => 'integer',
            'plazo_maximo' => 'integer',
            'frecuencias' => CastArregloPg::class.':texto',
            'metodo_amortizacion' => MetodoAmortizacion::class,
            'convencion_dias' => ConvencionDias::class,
            'tasa_base_anual' => CastDecimal::class.':12',
            'tipo_moratorio' => TipoMoratorio::class,
            'tasa_moratoria_anual' => CastDecimal::class.':12',
            'factor_moratorio' => CastDecimal::class.':12',
            'base_moratorio' => BaseMoratorio::class,
            'iva_tasa' => CastDecimal::class.':12',
            'iva_sobre_interes' => 'boolean',
            'iva_sobre_comisiones' => 'boolean',
            'iva_sobre_moratorios' => 'boolean',
            'cuota_incluye_iva' => 'boolean',
            'modo_redondeo' => ModoRedondeo::class,
            'escala_redondeo' => 'integer',
            'punto_redondeo' => PuntoRedondeo::class,
            'ajuste_diferencia_redondeo' => AjusteRedondeo::class,
            'orden_prelacion' => CastArregloPg::class.':texto',
            'estrategia_prelacion' => EstrategiaPrelacion::class,
            'tolerancia_dias_moratorio' => 'integer',
            'dias_gracia_primer_pago_max' => 'integer',
            'periodos_gracia_max' => 'integer',
            'tipo_gracia' => TipoGracia::class,
            'tratamiento_interes_gracia' => TratamientoInteresGracia::class,
            'ajuste_dia_inhabil' => AjusteDiaInhabil::class,
        ];
    }

    public function esBorrador(): bool
    {
        return $this->estado === EstadoVersion::Borrador;
    }

    /**
     * @return BelongsTo<ProductoCrediticio, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(ProductoCrediticio::class, 'producto_crediticio_id');
    }

    /**
     * @return BelongsTo<CalendarioOperativo, $this>
     */
    public function calendario(): BelongsTo
    {
        return $this->belongsTo(CalendarioOperativo::class, 'calendario_operativo_id');
    }

    /**
     * @return HasOne<PoliticaProducto, $this>
     */
    public function politica(): HasOne
    {
        return $this->hasOne(PoliticaProducto::class, 'version_producto_id');
    }

    /**
     * @return HasMany<ReglaTasa, $this>
     */
    public function reglasTasa(): HasMany
    {
        return $this->hasMany(ReglaTasa::class, 'version_producto_id')->orderBy('prioridad')->orderBy('id');
    }

    /**
     * @return HasMany<CargoProducto, $this>
     */
    public function cargos(): HasMany
    {
        return $this->hasMany(CargoProducto::class, 'version_producto_id')->orderBy('id');
    }

    /**
     * @return HasMany<SeguroProducto, $this>
     */
    public function seguros(): HasMany
    {
        return $this->hasMany(SeguroProducto::class, 'version_producto_id')->orderBy('id');
    }

    /**
     * @return HasMany<NivelAutorizacionProducto, $this>
     */
    public function nivelesAutorizacion(): HasMany
    {
        return $this->hasMany(NivelAutorizacionProducto::class, 'version_producto_id')->orderBy('nivel');
    }

    protected static function newFactory(): VersionProductoFactory
    {
        return VersionProductoFactory::new();
    }
}
