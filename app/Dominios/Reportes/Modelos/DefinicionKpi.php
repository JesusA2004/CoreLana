<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Definición versionada de un KPI (recuperación, ingreso base, mora…). Publicada = inmutable.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property int $version
 * @property string $nombre
 * @property string|null $descripcion
 * @property string $formula
 * @property array<string, mixed> $parametros
 * @property string $estado
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property int|null $creada_por
 * @property int|null $publicada_por
 * @property CarbonImmutable|null $publicada_en
 */
class DefinicionKpi extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'definiciones_kpi';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $attributes = ['parametros' => '{}'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'parametros' => 'array',
            'vigente_desde' => 'immutable_date',
            'vigente_hasta' => 'immutable_date',
            'publicada_en' => 'immutable_datetime',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'uuid' => $this->uuid, 'clave' => $this->clave, 'version' => $this->version, 'nombre' => $this->nombre,
            'descripcion' => $this->descripcion, 'formula' => $this->formula, 'parametros' => $this->parametros,
            'estado' => $this->estado, 'vigente_desde' => $this->vigente_desde->toDateString(),
            'vigente_hasta' => $this->vigente_hasta?->toDateString(), 'publicada_en' => $this->publicada_en?->toIso8601String(),
        ];
    }
}
