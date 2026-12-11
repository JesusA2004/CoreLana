<?php

namespace App\Dominios\Personas\Modelos;

use App\Dominios\Personas\Enums\EstadoColaborador;
use App\Dominios\Personas\Enums\OrigenColaborador;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rol colaborador (empleado). Alta manual o sincronizado desde People.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $persona_id
 * @property string $numero_empleado
 * @property int|null $puesto_id
 * @property int|null $sucursal_id
 * @property int|null $usuario_id
 * @property Carbon $fecha_alta
 * @property Carbon|null $fecha_baja
 * @property string|null $motivo_baja
 * @property EstadoColaborador $estado
 * @property OrigenColaborador $origen
 * @property int|null $people_id
 * @property Carbon|null $sincronizado_en
 * @property string|null $huella_people
 * @property-read Persona $persona
 * @property-read Puesto|null $puesto
 */
class Colaborador extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'colaboradores';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoColaborador::class,
            'origen' => OrigenColaborador::class,
            'fecha_alta' => 'date',
            'fecha_baja' => 'date',
            'sincronizado_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /** @return BelongsTo<Puesto, $this> */
    public function puesto(): BelongsTo
    {
        return $this->belongsTo(Puesto::class);
    }
}
