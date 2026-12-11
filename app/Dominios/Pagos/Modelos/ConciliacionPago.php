<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Vínculo de un pago con una conciliación bancaria de Tesorería (alimentado por eventos).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $pago_id
 * @property string $conciliacion_bancaria_uuid
 * @property string $estado
 * @property CarbonImmutable $conciliada_en
 * @property CarbonImmutable|null $deshecha_en
 * @property string $evento_uuid
 */
class ConciliacionPago extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'conciliaciones_pago';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['conciliada_en' => 'immutable_datetime', 'deshecha_en' => 'immutable_datetime'];
    }
}
