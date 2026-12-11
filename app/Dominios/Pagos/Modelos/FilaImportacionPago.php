<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Fila de una importación de pagos (con su validación y el pago que generó).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $importacion_id
 * @property int $numero_fila
 * @property string|null $numero_contrato
 * @property string|null $monto_texto
 * @property BigDecimal|null $monto
 * @property CarbonImmutable|null $fecha
 * @property string|null $referencia
 * @property int|null $credito_id
 * @property bool $valida
 * @property list<string>|null $errores
 * @property int|null $pago_id
 * @property CarbonImmutable|null $procesada_en
 */
class FilaImportacionPago extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'filas_importacion_pago';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'monto' => CastDecimal::class.':2',
            'fecha' => 'immutable_date',
            'valida' => 'boolean',
            'errores' => 'array',
            'procesada_en' => 'immutable_datetime',
            'credito_id' => 'integer',
            'pago_id' => 'integer',
            'numero_fila' => 'integer',
        ];
    }
}
