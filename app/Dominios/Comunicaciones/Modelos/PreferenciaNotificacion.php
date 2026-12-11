<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Opt-in/opt-out por usuario, categoría y canal. Sin fila = habilitado.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $usuario_id
 * @property string $categoria
 * @property string $canal
 * @property bool $habilitado
 */
class PreferenciaNotificacion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'preferencias_notificacion';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['habilitado' => 'boolean'];
    }
}
