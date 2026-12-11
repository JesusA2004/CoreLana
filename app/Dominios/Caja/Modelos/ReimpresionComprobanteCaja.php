<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Bitácora inmutable de reimpresiones de comprobantes de caja.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $comprobante_id
 * @property int $numero
 * @property int $usuario_id
 * @property string $motivo
 * @property CarbonImmutable $registrado_en
 */
class ReimpresionComprobanteCaja extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'reimpresiones_comprobantes_caja';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'comprobante_id' => 'integer',
            'numero' => 'integer',
            'usuario_id' => 'integer',
            'registrado_en' => 'immutable_datetime',
        ];
    }
}
