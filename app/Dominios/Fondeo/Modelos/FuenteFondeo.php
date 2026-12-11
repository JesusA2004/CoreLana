<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Modelos;

use App\Dominios\Fondeo\Enums\EstadoFuenteFondeo;
use App\Dominios\Fondeo\Enums\GarantiaFondeo;
use App\Dominios\Fondeo\Enums\TipoFuenteFondeo;
use App\Dominios\Fondeo\Enums\TipoTasaFondeo;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Database\Factories\Fondeo\FuenteFondeoFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Fuente de fondeo de la cartera (fondeador / fondo). Lendus: columna «Fondo».
 * Otros dominios la referencian por `fuente_fondeo_id` (solicitudes, condiciones, créditos).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property TipoFuenteFondeo $tipo
 * @property EstadoFuenteFondeo $estado
 * @property string $moneda
 * @property int|null $persona_id
 * @property TipoTasaFondeo $tipo_tasa
 * @property BigDecimal|null $tasa_pasiva_anual
 * @property string|null $tasa_referencia
 * @property string $convencion_dias
 * @property BigDecimal $comision_apertura
 * @property BigDecimal $comision_disposicion
 * @property BigDecimal $comision_no_disposicion
 * @property GarantiaFondeo $garantia_requerida
 * @property BigDecimal|null $porcentaje_garantia_liquida
 * @property BigDecimal|null $aforo
 * @property BigDecimal|null $porcentaje_cartera_elegible
 * @property BigDecimal|null $limite_exposicion
 * @property BigDecimal|null $monto_minimo_credito
 * @property BigDecimal|null $monto_maximo_credito
 * @property int|null $plazo_maximo_dias
 * @property int $prioridad
 * @property string|null $observaciones
 * @property int|null $creado_por
 * @property-read Collection<int, LineaFondeo> $lineas
 * @property-read Collection<int, ProductoElegibleFondeo> $productosElegibles
 * @property-read Collection<int, SucursalElegibleFondeo> $sucursalesElegibles
 */
class FuenteFondeo extends Model
{
    /** @use HasFactory<FuenteFondeoFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'fuentes_fondeo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoFuenteFondeo::class,
            'estado' => EstadoFuenteFondeo::class,
            'tipo_tasa' => TipoTasaFondeo::class,
            'garantia_requerida' => GarantiaFondeo::class,
            'tasa_pasiva_anual' => CastDecimal::class.':12',
            'comision_apertura' => CastDecimal::class.':12',
            'comision_disposicion' => CastDecimal::class.':12',
            'comision_no_disposicion' => CastDecimal::class.':12',
            'porcentaje_garantia_liquida' => CastDecimal::class.':12',
            'aforo' => CastDecimal::class.':12',
            'porcentaje_cartera_elegible' => CastDecimal::class.':12',
            'limite_exposicion' => CastDecimal::class.':2',
            'monto_minimo_credito' => CastDecimal::class.':2',
            'monto_maximo_credito' => CastDecimal::class.':2',
            'plazo_maximo_dias' => 'integer',
            'prioridad' => 'integer',
        ];
    }

    /** @return HasMany<LineaFondeo, $this> */
    public function lineas(): HasMany
    {
        return $this->hasMany(LineaFondeo::class);
    }

    /** @return HasMany<ProductoElegibleFondeo, $this> */
    public function productosElegibles(): HasMany
    {
        return $this->hasMany(ProductoElegibleFondeo::class);
    }

    /** @return HasMany<SucursalElegibleFondeo, $this> */
    public function sucursalesElegibles(): HasMany
    {
        return $this->hasMany(SucursalElegibleFondeo::class);
    }

    protected static function newFactory(): FuenteFondeoFactory
    {
        return FuenteFondeoFactory::new();
    }
}
