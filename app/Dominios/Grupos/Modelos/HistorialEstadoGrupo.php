<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Transición de estado del grupo. INMUTABLE (trigger corelana_prohibir_modificacion).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $grupo_solidario_id
 * @property string|null $estado_anterior
 * @property string $estado_nuevo
 * @property string|null $motivo
 * @property int|null $usuario_id
 */
class HistorialEstadoGrupo extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'historial_estado_grupo';

    protected $guarded = ['id', 'empresa_id'];
}
