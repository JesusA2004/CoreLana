<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Aplicación de un pago a una cuota × concepto (fila de «Ingresos Cobranza»). Inmutable: los
 * reversos agregan filas con importe negado y clase REVERSO.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $pago_id
 * @property int|null $reverso_pago_id
 * @property int $credito_id
 * @property int|null $cuota_id
 * @property string|null $cuota_uuid
 * @property int|null $numero_cuota
 * @property CarbonImmutable|null $fecha_cuota
 * @property string $categoria
 * @property string|null $tipo_concepto
 * @property string|null $codigo_concepto
 * @property BigDecimal $monto
 * @property string $clase_transaccion
 * @property string $operacion
 * @property bool $es_pago_adelantado
 * @property bool $es_excedente
 * @property int|null $dias_vencido_cuota
 * @property int|null $dias_atraso_contrato
 * @property string $tramo
 * @property int|null $gestor_vigente_id
 * @property int|null $gestor_operativo_id
 * @property CarbonImmutable $fecha_valor
 * @property CarbonImmutable $registrado_en
 * @property int|null $corte_id
 */
class AplicacionPago extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'aplicaciones_pago';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'monto' => CastDecimal::class.':2',
            'fecha_cuota' => 'immutable_date',
            'fecha_valor' => 'immutable_date',
            'registrado_en' => 'immutable_datetime',
            'es_pago_adelantado' => 'boolean',
            'es_excedente' => 'boolean',
            'numero_cuota' => 'integer',
            'dias_vencido_cuota' => 'integer',
            'dias_atraso_contrato' => 'integer',
        ];
    }
}
