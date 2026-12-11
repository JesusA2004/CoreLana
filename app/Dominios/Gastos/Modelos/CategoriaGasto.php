<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Modelos;

use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Categoría de gasto jerárquica. Clasificación y cuenta contable se heredan del padre si son NULL
 * (ServicioCategoriasGasto::resolver()).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $padre_id
 * @property string $clave
 * @property string $nombre
 * @property int|null $clasificacion_id
 * @property int|null $cuenta_contable_id
 * @property bool $requiere_comprobante
 * @property BigDecimal|null $requiere_autorizacion_desde
 * @property BigDecimal|null $autorizacion_dual_desde
 * @property bool $iva_aplicable
 * @property BigDecimal $tasa_iva
 * @property string|null $nombre_lendus
 * @property AlcanceAtribucionGasto|null $alcance_por_omision
 * @property bool $activa
 * @property int $orden
 * @property-read CategoriaGasto|null $padre
 * @property-read ClasificacionGasto|null $clasificacion
 * @property-read CuentaContable|null $cuentaContable
 */
class CategoriaGasto extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'categorias_gasto';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'padre_id' => 'integer',
            'clasificacion_id' => 'integer',
            'cuenta_contable_id' => 'integer',
            'requiere_comprobante' => 'boolean',
            'requiere_autorizacion_desde' => CastDecimal::class.':2',
            'autorizacion_dual_desde' => CastDecimal::class.':2',
            'iva_aplicable' => 'boolean',
            'tasa_iva' => CastDecimal::class.':12',
            'activa' => 'boolean',
            'alcance_por_omision' => AlcanceAtribucionGasto::class,
            'orden' => 'integer',
        ];
    }

    /** @return BelongsTo<CategoriaGasto, $this> */
    public function padre(): BelongsTo
    {
        return $this->belongsTo(CategoriaGasto::class, 'padre_id');
    }

    /** @return BelongsTo<ClasificacionGasto, $this> */
    public function clasificacion(): BelongsTo
    {
        return $this->belongsTo(ClasificacionGasto::class, 'clasificacion_id');
    }

    /** @return BelongsTo<CuentaContable, $this> */
    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_contable_id');
    }
}
