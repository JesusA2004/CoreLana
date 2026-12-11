<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Modelos;

use App\Dominios\Grupos\Enums\CargoIntegrante;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Membresía de una persona en un grupo (historial: las bajas conservan la fila con fecha y motivo).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $grupo_solidario_id
 * @property int $persona_id
 * @property int|null $cliente_id
 * @property CargoIntegrante $cargo
 * @property CarbonImmutable $fecha_alta
 * @property CarbonImmutable|null $fecha_baja
 * @property string|null $motivo_baja
 * @property int $ciclo_ingreso
 * @property int|null $ciclo_baja
 * @property bool $garante_solidario
 * @property int|null $alta_por
 * @property int|null $baja_por
 * @property-read GrupoSolidario $grupo
 * @property-read Persona $persona
 * @property-read Cliente|null $cliente
 */
class IntegranteGrupo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'integrantes_grupo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'cargo' => CargoIntegrante::class,
            'fecha_alta' => 'immutable_date',
            'fecha_baja' => 'immutable_date',
            'ciclo_ingreso' => 'integer',
            'ciclo_baja' => 'integer',
            'garante_solidario' => 'boolean',
        ];
    }

    /** @return BelongsTo<GrupoSolidario, $this> */
    public function grupo(): BelongsTo
    {
        return $this->belongsTo(GrupoSolidario::class, 'grupo_solidario_id');
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /** @return BelongsTo<Cliente, $this> */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function activo(): bool
    {
        return $this->fecha_baja === null;
    }
}
