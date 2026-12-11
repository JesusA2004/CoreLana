<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Modelos;

use App\Dominios\Gastos\Enums\DecisionAutorizacionGasto;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Voto de autorización/rechazo de un gasto. INMUTABLE (trigger) y con segregación en BD.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $gasto_id
 * @property int $usuario_id
 * @property DecisionAutorizacionGasto $decision
 * @property int $nivel
 * @property BigDecimal $monto
 * @property string|null $comentario
 * @property CarbonImmutable $created_at
 */
class AutorizacionGasto extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'autorizaciones_gasto';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    public static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las autorizaciones de gasto son inmutables.'));
        static::deleting(fn () => throw new LogicException('Las autorizaciones de gasto son inmutables.'));
    }

    protected function casts(): array
    {
        return [
            'gasto_id' => 'integer',
            'usuario_id' => 'integer',
            'decision' => DecisionAutorizacionGasto::class,
            'nivel' => 'integer',
            'monto' => CastDecimal::class.':2',
            'created_at' => 'immutable_datetime',
        ];
    }
}
