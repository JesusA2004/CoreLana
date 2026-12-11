<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $plan_id
 * @property string $modulo
 */
class ModuloPlan extends Model
{
    protected $table = 'modulos_plan';

    protected $guarded = ['id'];
}
