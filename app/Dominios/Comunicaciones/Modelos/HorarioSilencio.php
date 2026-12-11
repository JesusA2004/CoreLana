<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Horario de silencio personal (hora local de la empresa). Reemplaza al de la empresa.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $usuario_id
 * @property string $inicio
 * @property string $fin
 */
class HorarioSilencio extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'horarios_silencio_notificacion';

    protected $guarded = ['id', 'empresa_id'];
}
