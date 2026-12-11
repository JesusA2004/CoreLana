<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Mínimo/máximo de integrantes por tipo de producto (y opcionalmente por producto) en la empresa.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $tipo_producto
 * @property int|null $producto_crediticio_id
 * @property int $minimo_integrantes
 * @property int $maximo_integrantes
 * @property bool $permite_multiples_grupos
 */
class PoliticaIntegrantesGrupo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'politicas_integrantes_grupo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'minimo_integrantes' => 'integer',
            'maximo_integrantes' => 'integer',
            'permite_multiples_grupos' => 'boolean',
        ];
    }
}
