<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Historial INMUTABLE de transiciones de estado del gasto.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $gasto_id
 * @property string|null $estado_anterior
 * @property string $estado_nuevo
 * @property int|null $usuario_id
 * @property string|null $motivo
 * @property array<string, mixed>|null $datos
 * @property CarbonImmutable $created_at
 */
class HistorialEstadoGasto extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'historial_estados_gasto';

    protected $guarded = ['id', 'empresa_id'];

    public static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial de gastos es inmutable.'));
        static::deleting(fn () => throw new LogicException('El historial de gastos es inmutable.'));
    }

    protected function casts(): array
    {
        return [
            'gasto_id' => 'integer',
            'usuario_id' => 'integer',
            'datos' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
