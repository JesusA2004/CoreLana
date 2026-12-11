<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Dominios\Organizacion\Enums\EstadoSuscripcion;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $plan_id
 * @property EstadoSuscripcion $estado
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property-read Plan $plan
 */
class Suscripcion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'suscripciones';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoSuscripcion::class,
            'vigente_desde' => 'datetime',
            'vigente_hasta' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
