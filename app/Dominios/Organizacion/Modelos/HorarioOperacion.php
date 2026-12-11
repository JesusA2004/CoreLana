<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Horario de operación de una sucursal O de un nodo (exactamente uno).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $sucursal_id
 * @property int|null $nodo_operativo_id
 * @property int $dia_semana
 * @property string $apertura
 * @property string $cierre
 * @property string $zona_horaria
 * @property bool $activo
 * @property-read Sucursal|null $sucursal
 * @property-read NodoOperativo|null $nodoOperativo
 */
class HorarioOperacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'horarios_operacion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'dia_semana' => 'integer'];
    }

    /**
     * @return BelongsTo<Sucursal, $this>
     */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /**
     * @return BelongsTo<NodoOperativo, $this>
     */
    public function nodoOperativo(): BelongsTo
    {
        return $this->belongsTo(NodoOperativo::class);
    }
}
