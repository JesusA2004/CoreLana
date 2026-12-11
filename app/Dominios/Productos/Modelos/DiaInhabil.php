<?php

namespace App\Dominios\Productos\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $calendario_operativo_id
 * @property Carbon $fecha
 * @property string $descripcion
 */
class DiaInhabil extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'dias_inhabiles';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    /**
     * @return BelongsTo<CalendarioOperativo, $this>
     */
    public function calendario(): BelongsTo
    {
        return $this->belongsTo(CalendarioOperativo::class, 'calendario_operativo_id');
    }
}
