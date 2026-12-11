<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Modelos;

use App\Dominios\Cobranza\Enums\EstadoTarea;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Cuenta asignada temporalmente a un gestor volante por el gerente.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $volante_id
 * @property int|null $cobertura_id
 * @property int|null $asignacion_cartera_id
 * @property CarbonImmutable $desde
 * @property CarbonImmutable $hasta
 * @property EstadoTarea $estado
 * @property string $motivo
 * @property int $asignada_por
 * @property int|null $revocada_por
 * @property CarbonImmutable|null $revocada_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AsignacionTareaCobranza extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'asignaciones_tarea_cobranza';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoTarea::class,
            'desde' => 'datetime', 'hasta' => 'datetime', 'revocada_en' => 'datetime',
        ];
    }
}
