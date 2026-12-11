<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Dominios\Organizacion\Enums\TipoBaseNodo;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Tipo de nodo configurable por empresa sobre una clase base.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property TipoBaseNodo $tipo_base
 * @property bool $es_movil
 * @property bool $requiere_geocerca
 * @property bool $activo
 */
class TipoNodo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'tipos_nodo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo_base' => TipoBaseNodo::class,
            'es_movil' => 'boolean',
            'requiere_geocerca' => 'boolean',
            'activo' => 'boolean',
        ];
    }
}
