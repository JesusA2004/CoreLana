<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Ejecución del desembolso (INMUTABLE; solo admite asignar corte_id una vez).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int $solicitud_desembolso_id
 * @property int $credito_id
 * @property int $sucursal_id
 * @property MetodoDesembolso $metodo
 * @property string $canal
 * @property string $moneda
 * @property BigDecimal $monto_credito
 * @property BigDecimal $descuento_apertura
 * @property BigDecimal $descuento_seguro
 * @property BigDecimal $descuento_subproductos
 * @property BigDecimal $descuento_refinanciamiento
 * @property BigDecimal $descuento_garantia_liquida
 * @property BigDecimal $descuento_otros
 * @property BigDecimal $total_descuentos
 * @property BigDecimal $monto_neto_entregado
 * @property CarbonImmutable $fecha_valor
 * @property CarbonImmutable $dispersado_en
 * @property CarbonImmutable $registrado_en
 * @property int|null $corte_id
 * @property string|null $referencia_bancaria
 * @property string|null $clave_rastreo
 * @property int|null $cuenta_bancaria_id
 * @property int|null $caja_id
 * @property int|null $sesion_caja_id
 * @property string|null $movimiento_caja_uuid
 * @property int|null $intento_desembolso_id
 * @property int|null $operado_por
 * @property int|null $ruta_id
 * @property int|null $cobertura_id
 * @property string|null $uuid_operacion_campo
 * @property string|null $cuenta_medio_pago
 * @property string|null $poliza_uuid
 * @property string $contabilizacion
 * @property array<string, mixed> $metadatos
 */
class Desembolso extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'desembolsos';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        $casts = [
            'solicitud_desembolso_id' => 'integer',
            'credito_id' => 'integer',
            'sucursal_id' => 'integer',
            'corte_id' => 'integer',
            'cuenta_bancaria_id' => 'integer',
            'caja_id' => 'integer',
            'sesion_caja_id' => 'integer',
            'intento_desembolso_id' => 'integer',
            'operado_por' => 'integer',
            'ruta_id' => 'integer',
            'cobertura_id' => 'integer',
            'metodo' => MetodoDesembolso::class,
            'fecha_valor' => 'immutable_date',
            'dispersado_en' => 'immutable_datetime',
            'registrado_en' => 'immutable_datetime',
            'metadatos' => 'array',
        ];
        foreach (['monto_credito', 'descuento_apertura', 'descuento_seguro', 'descuento_subproductos', 'descuento_refinanciamiento', 'descuento_garantia_liquida', 'descuento_otros', 'total_descuentos', 'monto_neto_entregado'] as $monto) {
            $casts[$monto] = CastDecimal::class.':2';
        }

        return $casts;
    }
}
