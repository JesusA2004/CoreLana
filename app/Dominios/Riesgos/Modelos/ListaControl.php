<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Dominios\Riesgos\Enums\TipoListaControl;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Lista de control PLD importada (interna, lista negra, PEP, OFAC, UIF...).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property TipoListaControl $tipo
 * @property string $nombre
 * @property string|null $fuente
 * @property string|null $archivo_nombre
 * @property string|null $archivo_sha256
 * @property int $total_registros
 * @property int $registros_rechazados
 * @property bool $activa
 * @property int|null $importada_por
 * @property CarbonInterface $importada_en
 */
class ListaControl extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'listas_control';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['tipo' => TipoListaControl::class, 'activa' => 'boolean', 'importada_en' => 'datetime'];
    }
}
