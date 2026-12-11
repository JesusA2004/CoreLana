<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Modelos;

use App\Dominios\Gastos\Enums\TipoKpiGasto;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Clasificación KPI configurable (renta, combustible, nómina…) con su tratamiento en OPEX/EBITDA.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property TipoKpiGasto $tipo_kpi
 * @property bool $cuenta_para_opex
 * @property bool $cuenta_para_ebitda
 * @property bool $activa
 * @property int $orden
 */
class ClasificacionGasto extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'clasificaciones_gasto';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo_kpi' => TipoKpiGasto::class,
            'cuenta_para_opex' => 'boolean',
            'cuenta_para_ebitda' => 'boolean',
            'activa' => 'boolean',
            'orden' => 'integer',
        ];
    }
}
