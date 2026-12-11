<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Voto de autorización (inmutable). La autorización dual exige dos usuarios distintos en la misma ronda.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $solicitud_desembolso_id
 * @property int $usuario_id
 * @property int $ronda
 * @property int $nivel
 * @property BigDecimal $monto
 * @property string|null $comentario
 * @property CarbonImmutable $created_at
 */
class AutorizacionDesembolso extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'autorizaciones_desembolso';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'solicitud_desembolso_id' => 'integer',
            'usuario_id' => 'integer',
            'ronda' => 'integer',
            'nivel' => 'integer',
            'monto' => CastDecimal::class.':2',
            'created_at' => 'immutable_datetime',
        ];
    }
}
