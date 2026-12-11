<?php

namespace App\Dominios\Personas\Modelos;

use App\Dominios\Personas\Enums\EstadoCliente;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rol cliente de una persona (uno por persona y empresa).
 * Otros dominios obtienen el cliente por uuid: Cliente::where('uuid', $uuid)->firstOrFail()
 * (el alcance de empresa se aplica solo).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $persona_id
 * @property string $numero_cliente
 * @property int|null $sucursal_id
 * @property int|null $nodo_id
 * @property int|null $gestor_usuario_id
 * @property string|null $segmento
 * @property string|null $clasificacion
 * @property int $ciclo
 * @property EstadoCliente $estado
 * @property Carbon|null $alta_en
 * @property-read Persona $persona
 */
class Cliente extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'clientes';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'numero_cliente'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoCliente::class,
            'ciclo' => 'integer',
            'alta_en' => 'datetime',
            'baja_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
