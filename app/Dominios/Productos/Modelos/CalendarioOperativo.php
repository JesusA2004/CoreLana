<?php

namespace App\Dominios\Productos\Modelos;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Productos\Soporte\CastArregloPg;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Calendario operativo (días de descanso semanales + días inhábiles por fecha), por empresa y
 * opcionalmente por sucursal. Los días inhábiles son hechos del calendario, no parte de la
 * versión: agregar un feriado afecta los cálculos de fechas futuros, nunca los ya generados.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $sucursal_id
 * @property string $clave
 * @property string $nombre
 * @property list<int> $dias_descanso
 * @property bool $activo
 * @property-read Sucursal|null $sucursal
 */
class CalendarioOperativo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'calendarios_operativos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'dias_descanso' => CastArregloPg::class.':entero',
            'activo' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Sucursal, $this>
     */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    /**
     * @return HasMany<DiaInhabil, $this>
     */
    public function diasInhabiles(): HasMany
    {
        return $this->hasMany(DiaInhabil::class, 'calendario_operativo_id')->orderBy('fecha');
    }
}
