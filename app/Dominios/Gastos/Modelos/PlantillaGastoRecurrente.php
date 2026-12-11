<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Modelos;

use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Enums\PeriodicidadGasto;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Plantilla de gasto recurrente (renta, servicios…) que genera borradores por periodo.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $nombre
 * @property int $categoria_id
 * @property int|null $proveedor_id
 * @property int $sucursal_id
 * @property int|null $nodo_operativo_id
 * @property int|null $centro_costo_id
 * @property string $concepto
 * @property BigDecimal $subtotal
 * @property BigDecimal $iva
 * @property BigDecimal $total
 * @property string $moneda
 * @property MedioPagoGasto $medio_pago
 * @property int|null $cuenta_bancaria_id
 * @property int $responsable_id
 * @property AlcanceAtribucionGasto|null $alcance_atribucion
 * @property int|null $atribuido_usuario_id
 * @property int|null $atribuido_ruta_id
 * @property PeriodicidadGasto $periodicidad
 * @property int $dia
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property string|null $ultimo_periodo_generado
 * @property bool $activa
 * @property int|null $creado_por
 */
class PlantillaGastoRecurrente extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'plantillas_gasto_recurrente';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'categoria_id' => 'integer',
            'proveedor_id' => 'integer',
            'sucursal_id' => 'integer',
            'nodo_operativo_id' => 'integer',
            'centro_costo_id' => 'integer',
            'subtotal' => CastDecimal::class.':2',
            'iva' => CastDecimal::class.':2',
            'total' => CastDecimal::class.':2',
            'medio_pago' => MedioPagoGasto::class,
            'cuenta_bancaria_id' => 'integer',
            'responsable_id' => 'integer',
            'alcance_atribucion' => AlcanceAtribucionGasto::class,
            'atribuido_usuario_id' => 'integer',
            'atribuido_ruta_id' => 'integer',
            'periodicidad' => PeriodicidadGasto::class,
            'dia' => 'integer',
            'vigente_desde' => 'immutable_date',
            'vigente_hasta' => 'immutable_date',
            'activa' => 'boolean',
            'creado_por' => 'integer',
        ];
    }
}
