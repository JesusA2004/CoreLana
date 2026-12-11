<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Periodo de cobranza (metas al abrir, foto de efectividad al cerrar).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property CarbonImmutable $desde
 * @property CarbonImmutable $hasta
 * @property int|null $periodo_reporte_id
 * @property int $dias_tolerancia_sano
 * @property string $estado abierto | cerrado
 * @property int $generado_por
 * @property CarbonImmutable $generado_en
 * @property int|null $cerrado_por
 * @property CarbonImmutable|null $cerrado_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PeriodoCobranza extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'periodos_cobranza';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'desde' => 'date', 'hasta' => 'date', 'generado_en' => 'datetime', 'cerrado_en' => 'datetime',
            'dias_tolerancia_sano' => 'integer', 'periodo_reporte_id' => 'integer',
        ];
    }

    public function cerrado(): bool
    {
        return $this->estado === 'cerrado';
    }
}
