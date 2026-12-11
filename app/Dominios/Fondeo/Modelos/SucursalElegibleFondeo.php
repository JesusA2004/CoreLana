<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Criterio de elegibilidad: sucursal admitida por la fuente (sin filas = todas las sucursales).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $fuente_fondeo_id
 * @property int $sucursal_id
 */
class SucursalElegibleFondeo extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'sucursales_elegibles_fondeo';

    protected $guarded = ['id', 'empresa_id'];
}
