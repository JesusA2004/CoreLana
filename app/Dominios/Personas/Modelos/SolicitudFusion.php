<?php

namespace App\Dominios\Personas\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla solicitudes_fusion_personas (dominio Personas).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $uuid
 * @property int $persona_origen_id
 * @property int $persona_destino_id
 * @property string $estado
 * @property int|null $solicitada_por
 * @property array<string, int>|null $resumen
 */
class SolicitudFusion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'solicitudes_fusion_personas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['aplicada_en' => 'datetime', 'resumen' => 'array'];
    }
}
