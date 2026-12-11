<?php

namespace App\Dominios\Personas\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Tabla domicilios (dominio Personas).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $uuid
 * @property int $persona_id
 * @property string $tipo
 * @property string $calle
 * @property bool $vigente
 * @property int|null $consentimiento_id
 */
class Domicilio extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'domicilios';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    /** WKB crudo de PostGIS: se expone como latitud/longitud vía coordenadas(). */
    protected $hidden = ['ubicacion'];

    /**
     * Fija la ubicación (geography Point 4326). Requiere consentimiento de geolocalización
     * y origen (CHECK en BD).
     */
    public function fijarUbicacion(string $latitud, string $longitud): void
    {
        // Parámetros enlazados (nunca interpolar coordenadas en SQL). ST_MakePoint(x=lng, y=lat).
        DB::update(
            'UPDATE domicilios SET ubicacion = ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326)::geography WHERE id = ?',
            [$longitud, $latitud, $this->getKey()]
        );
    }

    /**
     * @return array{latitud: string, longitud: string}|null
     */
    public function coordenadas(): ?array
    {
        $fila = DB::selectOne(
            'SELECT ST_Y(ubicacion::geometry) AS lat, ST_X(ubicacion::geometry) AS lng FROM domicilios WHERE id = ? AND ubicacion IS NOT NULL',
            [$this->getKey()]
        );

        return $fila === null ? null : ['latitud' => (string) $fila->lat, 'longitud' => (string) $fila->lng];
    }

    protected function casts(): array
    {
        return ['vigente' => 'boolean', 'verificado_en' => 'datetime'];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
