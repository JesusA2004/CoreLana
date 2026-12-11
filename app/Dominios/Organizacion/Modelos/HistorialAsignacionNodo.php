<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Dominios\Organizacion\Enums\EstadoOperativoNodo;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $empresa_id
 * @property int $nodo_operativo_id
 * @property int|null $responsable_usuario_id
 * @property EstadoOperativoNodo $estado_operativo
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property string|null $motivo
 * @property int|null $registrado_por
 */
class HistorialAsignacionNodo extends Model
{
    use PerteneceAEmpresa;

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = null;

    protected $table = 'historial_asignaciones_nodo';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado_operativo' => EstadoOperativoNodo::class,
            'vigente_desde' => 'datetime',
            'vigente_hasta' => 'datetime',
        ];
    }
}
