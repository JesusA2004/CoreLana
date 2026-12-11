<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $empresa_id
 * @property string $modulo
 * @property bool $activo
 * @property CarbonImmutable|null $activado_en
 * @property CarbonImmutable|null $desactivado_en
 */
class ModuloEmpresa extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'modulos_empresa';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'activado_en' => 'datetime', 'desactivado_en' => 'datetime'];
    }
}
