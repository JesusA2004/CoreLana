<?php

namespace App\Dominios\Productos\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Nivel de facultad de autorización por monto (rangos inclusivos, sin traslape: EXCLUDE en BD).
 * Originación decide quién aprueba una solicitud según estos niveles.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $version_producto_id
 * @property int $nivel
 * @property BigDecimal $monto_desde
 * @property BigDecimal|null $monto_hasta
 * @property string $instancia
 * @property int $aprobaciones_requeridas
 */
class NivelAutorizacionProducto extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'niveles_autorizacion_producto';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'nivel' => 'integer',
            'monto_desde' => CastDecimal::class.':2',
            'monto_hasta' => CastDecimal::class.':2',
            'aprobaciones_requeridas' => 'integer',
        ];
    }
}
