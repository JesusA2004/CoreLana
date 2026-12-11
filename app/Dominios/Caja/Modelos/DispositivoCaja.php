<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dispositivo autorizado para operar una caja.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $caja_id
 * @property int $dispositivo_id
 * @property int|null $autorizado_por
 * @property CarbonImmutable|null $created_at
 * @property-read Dispositivo $dispositivo
 */
class DispositivoCaja extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'dispositivos_caja';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'caja_id' => 'integer',
            'dispositivo_id' => 'integer',
            'autorizado_por' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Dispositivo, $this>
     */
    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }
}
