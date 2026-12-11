<?php

namespace App\Dominios\Contabilidad\Modelos;

use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Regla de contabilización automática: evento (+ producto/versión opcional) -> líneas
 * concepto -> cuenta de cargo / cuenta de abono.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $evento
 * @property int|null $producto_id
 * @property int|null $version_producto_id
 * @property TipoPoliza $tipo_poliza
 * @property string $descripcion
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property bool $activa
 * @property bool $es_plantilla
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ReglaContabilizacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'reglas_contabilizacion';

    protected $guarded = ['id', 'uuid'];

    protected function casts(): array
    {
        return [
            'producto_id' => 'integer',
            'version_producto_id' => 'integer',
            'tipo_poliza' => TipoPoliza::class,
            'vigente_desde' => 'immutable_date',
            'vigente_hasta' => 'immutable_date',
            'activa' => 'boolean',
            'es_plantilla' => 'boolean',
        ];
    }

    /**
     * @return HasMany<LineaReglaContabilizacion, $this>
     */
    public function lineas(): HasMany
    {
        return $this->hasMany(LineaReglaContabilizacion::class, 'regla_id')->orderBy('orden')->orderBy('id');
    }
}
