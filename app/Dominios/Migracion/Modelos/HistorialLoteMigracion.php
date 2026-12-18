<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Historial inmutable de estados del lote.
 *
 * @property int $id
 * @property int $lote_id
 * @property string|null $estado_anterior
 * @property string $estado_nuevo
 */
class HistorialLoteMigracion extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'historial_lotes_migracion';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['metadatos' => 'array', 'ocurrido_en' => 'datetime'];
    }
}
