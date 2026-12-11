<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Etiqueta (código libre) de una solicitud.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property string $etiqueta
 * @property int|null $creado_por
 */
class EtiquetaSolicitud extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'etiquetas_solicitud';

    protected $guarded = ['id', 'empresa_id'];
}
