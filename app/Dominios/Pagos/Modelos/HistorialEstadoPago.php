<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Transición de estado de un pago (inmutable).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $pago_id
 * @property string|null $estado_anterior
 * @property string $estado_nuevo
 * @property int|null $usuario_id
 * @property array<string, mixed>|null $datos
 * @property CarbonImmutable $created_at
 */
class HistorialEstadoPago extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'historial_estado_pago';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['datos' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
