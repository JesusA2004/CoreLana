<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Crédito incluido en un traspaso (pendiente → procesado | omitido).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $traspaso_id
 * @property int $credito_id
 * @property int|null $asignacion_origen_id
 * @property int|null $asignacion_destino_id
 * @property int|null $titular_origen_id
 * @property string $estado
 * @property string|null $motivo_omision
 * @property CarbonImmutable|null $procesado_en
 */
class DetalleTraspasoCartera extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'detalle_traspaso_cartera';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['procesado_en' => 'datetime'];
    }
}
