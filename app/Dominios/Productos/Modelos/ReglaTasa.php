<?php

namespace App\Dominios\Productos\Modelos;

use App\Dominios\Productos\Soporte\CastArregloPg;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Regla de tasa condicional de una versión de producto.
 *
 * Semántica (ver docs/productos-crediticios.md):
 *  - Todos los rangos son INCLUSIVOS en ambos extremos: monto_minimo <= monto <= monto_maximo,
 *    plazo_minimo <= plazo <= plazo_maximo, ciclo_minimo <= ciclo <= ciclo_maximo,
 *    vigente_desde <= fecha <= vigente_hasta.
 *  - NULL en un límite = sin límite; NULL en una lista = aplica a todos.
 *  - Se evalúan por prioridad ascendente (1 primero); gana la primera que cumple TODAS las
 *    condiciones. Si ninguna aplica se usa tasa_base_anual de la versión.
 *  - Dos reglas con la misma prioridad no pueden traslaparse (validado al guardar).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $version_producto_id
 * @property string|null $nombre
 * @property int $prioridad
 * @property BigDecimal|null $monto_minimo
 * @property BigDecimal|null $monto_maximo
 * @property int|null $plazo_minimo
 * @property int|null $plazo_maximo
 * @property list<string>|null $frecuencias
 * @property int|null $ciclo_minimo
 * @property int|null $ciclo_maximo
 * @property list<string>|null $segmentos
 * @property list<string>|null $sucursales
 * @property Carbon|null $vigente_desde
 * @property Carbon|null $vigente_hasta
 * @property BigDecimal $tasa_anual
 * @property BigDecimal|null $tasa_moratoria_anual
 */
class ReglaTasa extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'reglas_tasa';

    public const CAMPOS = [
        'nombre', 'prioridad', 'monto_minimo', 'monto_maximo', 'plazo_minimo', 'plazo_maximo',
        'frecuencias', 'ciclo_minimo', 'ciclo_maximo', 'segmentos', 'sucursales',
        'vigente_desde', 'vigente_hasta', 'tasa_anual', 'tasa_moratoria_anual',
    ];

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'prioridad' => 'integer',
            'monto_minimo' => CastDecimal::class.':2',
            'monto_maximo' => CastDecimal::class.':2',
            'plazo_minimo' => 'integer',
            'plazo_maximo' => 'integer',
            'frecuencias' => CastArregloPg::class.':texto',
            'ciclo_minimo' => 'integer',
            'ciclo_maximo' => 'integer',
            'segmentos' => CastArregloPg::class.':texto',
            'sucursales' => CastArregloPg::class.':uuid',
            'vigente_desde' => 'date',
            'vigente_hasta' => 'date',
            'tasa_anual' => CastDecimal::class.':12',
            'tasa_moratoria_anual' => CastDecimal::class.':12',
        ];
    }

    /**
     * @return BelongsTo<VersionProducto, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionProducto::class, 'version_producto_id');
    }
}
