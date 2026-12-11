<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Visita de investigación (domicilio/negocio). La ubicación es geography(Point,4326) y la
 * distancia al domicilio declarado se calcula con PostGIS (ST_Distance sobre geography = metros).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property string $tipo
 * @property string $estado
 * @property CarbonImmutable $programada_para
 * @property int $investigador_usuario_id
 * @property int|null $domicilio_id
 * @property CarbonImmutable|null $realizada_en
 * @property string|null $resultado
 * @property string|null $observaciones
 * @property BigDecimal|null $precision_metros
 * @property string|null $origen_ubicacion
 * @property BigDecimal|null $distancia_domicilio_metros
 * @property int|null $programada_por
 */
class VisitaInvestigacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'visitas_investigacion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['ubicacion'];

    protected function casts(): array
    {
        return [
            'programada_para' => 'datetime',
            'realizada_en' => 'datetime',
            'precision_metros' => CastDecimal::class.':2',
            'distancia_domicilio_metros' => CastDecimal::class.':2',
        ];
    }

    /** @return HasMany<EvidenciaVisita, $this> */
    public function evidencias(): HasMany
    {
        return $this->hasMany(EvidenciaVisita::class, 'visita_investigacion_id');
    }

    /**
     * @return array{latitud: string, longitud: string}|null
     */
    public function coordenadas(): ?array
    {
        $fila = DB::selectOne(
            'SELECT ST_Y(ubicacion::geometry) AS lat, ST_X(ubicacion::geometry) AS lng FROM visitas_investigacion WHERE id = ? AND ubicacion IS NOT NULL',
            [$this->getKey()]
        );

        return $fila === null ? null : ['latitud' => (string) $fila->lat, 'longitud' => (string) $fila->lng];
    }
}
