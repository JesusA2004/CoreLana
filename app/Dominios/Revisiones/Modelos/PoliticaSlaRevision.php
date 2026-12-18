<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * SLA por tipo de caso y empresa.
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $tipo
 * @property int $horas_atencion
 * @property int $horas_escalamiento
 * @property int|null $prioridad
 * @property bool $activa
 * @property int|null $actualizado_por
 */
class PoliticaSlaRevision extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'politicas_sla_revision';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'horas_atencion' => 'integer',
            'horas_escalamiento' => 'integer',
            'prioridad' => 'integer',
            'activa' => 'boolean',
            'actualizado_por' => 'integer',
        ];
    }
}
