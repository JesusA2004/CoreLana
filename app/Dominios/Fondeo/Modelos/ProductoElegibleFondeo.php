<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Criterio de elegibilidad: producto admitido por la fuente (sin filas = todos los productos).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $fuente_fondeo_id
 * @property int $producto_crediticio_id
 */
class ProductoElegibleFondeo extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'productos_elegibles_fondeo';

    protected $guarded = ['id', 'empresa_id'];
}
