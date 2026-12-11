<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $plan_id
 * @property string $recurso
 * @property int $maximo
 */
class LimitePlan extends Model
{
    protected $table = 'limites_plan';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['maximo' => 'integer'];
    }
}
