<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Plantilla de contrato: vista Blade + código de versión, por producto o general de la empresa.
 * es_ejemplo = true imprime "Plantilla de ejemplo — requiere revisión legal".
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $producto_crediticio_id
 * @property string $codigo
 * @property string $version
 * @property string $vista
 * @property bool $es_ejemplo
 * @property bool $activa
 * @property int|null $registrada_por
 */
class PlantillaContrato extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const VISTA_EJEMPLO = 'pdf.contratos.ejemplo';

    public const CODIGO_EJEMPLO = 'contrato_ejemplo';

    public const VERSION_EJEMPLO = 'ejemplo-1';

    protected $table = 'plantillas_contrato';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['es_ejemplo' => 'boolean', 'activa' => 'boolean'];
    }
}
