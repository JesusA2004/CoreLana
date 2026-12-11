<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Modelos;

use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Models\User;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Gasto (solicitud de egreso). Estados en EstadoGasto; transiciones e inmutabilidad de importes
 * reforzadas por el trigger gastos_validar.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int $sucursal_id
 * @property int|null $nodo_operativo_id
 * @property int|null $centro_costo_id
 * @property int $categoria_id
 * @property int $clasificacion_id
 * @property int|null $cuenta_contable_id
 * @property int|null $proveedor_id
 * @property int|null $plantilla_id
 * @property string|null $periodo_recurrente
 * @property int|null $sucursal_destino_id
 * @property string $concepto
 * @property string|null $observacion
 * @property string|null $justificacion
 * @property BigDecimal $subtotal
 * @property BigDecimal $iva
 * @property BigDecimal $total
 * @property BigDecimal $monto_empleado
 * @property BigDecimal $monto_empresa
 * @property string $moneda
 * @property CarbonImmutable $fecha_gasto
 * @property CarbonImmutable $registrado_en
 * @property MedioPagoGasto $medio_pago
 * @property int|null $cuenta_bancaria_id
 * @property string|null $referencia_pago
 * @property int|null $caja_id
 * @property int|null $sesion_caja_id
 * @property int|null $zona_id
 * @property int|null $region_id
 * @property AlcanceAtribucionGasto $alcance_atribucion
 * @property int|null $atribuido_usuario_id
 * @property int|null $atribuido_ruta_id
 * @property bool $prorrateado
 * @property int|null $movimiento_caja_id
 * @property EstadoGasto $estado
 * @property int $aprobaciones_requeridas
 * @property int $solicitado_por
 * @property CarbonImmutable|null $solicitado_en
 * @property int|null $autorizado_por
 * @property CarbonImmutable|null $autorizado_en
 * @property int|null $pagado_por
 * @property CarbonImmutable|null $pagado_en
 * @property CarbonImmutable|null $fecha_pago
 * @property int|null $comprobado_por
 * @property CarbonImmutable|null $comprobado_en
 * @property int|null $cerrado_por
 * @property CarbonImmutable|null $cerrado_en
 * @property string|null $motivo_cierre
 * @property int|null $poliza_reconocimiento_id
 * @property int|null $poliza_pago_id
 * @property int $creado_por
 * @property-read CategoriaGasto $categoria
 * @property-read ClasificacionGasto $clasificacion
 * @property-read ProveedorGasto|null $proveedor
 * @property-read User $solicitante
 * @property-read Collection<int, AutorizacionGasto> $autorizaciones
 * @property-read Collection<int, ComprobanteGasto> $comprobantes
 * @property-read Collection<int, ProrrateoGasto> $prorrateos
 * @property-read User|null $atribuidoUsuario
 * @property-read Ruta|null $atribuidoRuta
 */
class Gasto extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'gastos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'sucursal_id' => 'integer',
            'nodo_operativo_id' => 'integer',
            'centro_costo_id' => 'integer',
            'categoria_id' => 'integer',
            'clasificacion_id' => 'integer',
            'cuenta_contable_id' => 'integer',
            'proveedor_id' => 'integer',
            'plantilla_id' => 'integer',
            'sucursal_destino_id' => 'integer',
            'subtotal' => CastDecimal::class.':2',
            'iva' => CastDecimal::class.':2',
            'total' => CastDecimal::class.':2',
            'monto_empleado' => CastDecimal::class.':2',
            'monto_empresa' => CastDecimal::class.':2',
            'fecha_gasto' => 'immutable_date',
            'registrado_en' => 'immutable_datetime',
            'medio_pago' => MedioPagoGasto::class,
            'cuenta_bancaria_id' => 'integer',
            'caja_id' => 'integer',
            'sesion_caja_id' => 'integer',
            'zona_id' => 'integer',
            'region_id' => 'integer',
            'alcance_atribucion' => AlcanceAtribucionGasto::class,
            'atribuido_usuario_id' => 'integer',
            'atribuido_ruta_id' => 'integer',
            'prorrateado' => 'boolean',
            'movimiento_caja_id' => 'integer',
            'estado' => EstadoGasto::class,
            'aprobaciones_requeridas' => 'integer',
            'solicitado_por' => 'integer',
            'solicitado_en' => 'immutable_datetime',
            'autorizado_por' => 'integer',
            'autorizado_en' => 'immutable_datetime',
            'pagado_por' => 'integer',
            'pagado_en' => 'immutable_datetime',
            'fecha_pago' => 'immutable_date',
            'comprobado_por' => 'integer',
            'comprobado_en' => 'immutable_datetime',
            'cerrado_por' => 'integer',
            'cerrado_en' => 'immutable_datetime',
            'poliza_reconocimiento_id' => 'integer',
            'poliza_pago_id' => 'integer',
            'creado_por' => 'integer',
        ];
    }

    /** Ámbito organizacional del gasto para el Autorizador. */
    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id ?? app(ContextoEmpresa::class)->idRequerido(), sucursalId: $this->sucursal_id, nodoId: $this->nodo_operativo_id);
    }

    /** @return BelongsTo<CategoriaGasto, $this> */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaGasto::class, 'categoria_id');
    }

    /** @return BelongsTo<ClasificacionGasto, $this> */
    public function clasificacion(): BelongsTo
    {
        return $this->belongsTo(ClasificacionGasto::class, 'clasificacion_id');
    }

    /** @return BelongsTo<ProveedorGasto, $this> */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(ProveedorGasto::class, 'proveedor_id');
    }

    /** Relaciones que necesita GastoRecurso (carga ansiosa: los modelos son estrictos). */
    public const RELACIONES_RECURSO = ['categoria', 'clasificacion', 'proveedor', 'solicitante', 'autorizador', 'sucursal', 'cuentaBancaria', 'prorrateos.usuario', 'prorrateos.ruta', 'prorrateos.sucursal', 'atribuidoUsuario', 'atribuidoRuta'];

    /** @return BelongsTo<Sucursal, $this> */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    /** @return BelongsTo<CuentaBancaria, $this> */
    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class, 'cuenta_bancaria_id');
    }

    /** @return BelongsTo<User, $this> */
    public function autorizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autorizado_por');
    }

    /** @return BelongsTo<User, $this> */
    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por');
    }

    /** @return HasMany<AutorizacionGasto, $this> */
    public function autorizaciones(): HasMany
    {
        return $this->hasMany(AutorizacionGasto::class, 'gasto_id');
    }

    /** @return HasMany<ComprobanteGasto, $this> */
    public function comprobantes(): HasMany
    {
        return $this->hasMany(ComprobanteGasto::class, 'gasto_id');
    }

    /** @return HasMany<ProrrateoGasto, $this> */
    public function prorrateos(): HasMany
    {
        return $this->hasMany(ProrrateoGasto::class, 'gasto_id')->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function atribuidoUsuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'atribuido_usuario_id');
    }

    /** @return BelongsTo<Ruta, $this> */
    public function atribuidoRuta(): BelongsTo
    {
        return $this->belongsTo(Ruta::class, 'atribuido_ruta_id');
    }
}
