<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Modelos;

use App\Dominios\Grupos\Enums\EstadoGrupo;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Database\Factories\Grupos\GrupoSolidarioFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Grupo solidario. Otros dominios lo referencian por `grupo_id` (solicitudes, condiciones, créditos).
 * `ubicacion_reunion` (geography) se escribe/lee con SQL espacial en ServicioGrupos.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property int $sucursal_id
 * @property int|null $nodo_id
 * @property int|null $producto_crediticio_id
 * @property int|null $promotor_usuario_id
 * @property int|null $coordinador_usuario_id
 * @property int|null $dia_reunion
 * @property string|null $hora_reunion
 * @property string|null $lugar_reunion
 * @property int|null $domicilio_reunion_id
 * @property int $ciclo_actual
 * @property EstadoGrupo $estado
 * @property CarbonImmutable $fecha_formacion
 * @property CarbonImmutable|null $fecha_disolucion
 * @property bool $garantia_solidaria
 * @property bool $garantia_cruzada
 * @property int|null $creado_por
 * @property-read Collection<int, IntegranteGrupo> $integrantes
 * @property-read Collection<int, CicloGrupo> $ciclos
 */
class GrupoSolidario extends Model
{
    /** @use HasFactory<GrupoSolidarioFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'grupos_solidarios';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'clave', 'ubicacion_reunion'];

    protected $hidden = ['ubicacion_reunion'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoGrupo::class,
            'fecha_formacion' => 'immutable_date',
            'fecha_disolucion' => 'immutable_date',
            'garantia_solidaria' => 'boolean',
            'garantia_cruzada' => 'boolean',
            'ciclo_actual' => 'integer',
            'dia_reunion' => 'integer',
        ];
    }

    /** @return HasMany<IntegranteGrupo, $this> */
    public function integrantes(): HasMany
    {
        return $this->hasMany(IntegranteGrupo::class);
    }

    /** @return HasMany<IntegranteGrupo, $this> */
    public function integrantesActivos(): HasMany
    {
        return $this->hasMany(IntegranteGrupo::class)->whereNull('fecha_baja');
    }

    /** @return HasMany<CicloGrupo, $this> */
    public function ciclos(): HasMany
    {
        return $this->hasMany(CicloGrupo::class)->orderBy('numero');
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion(empresaId: $this->empresa_id, sucursalId: $this->sucursal_id, nodoId: $this->nodo_id);
    }

    protected static function newFactory(): GrupoSolidarioFactory
    {
        return GrupoSolidarioFactory::new();
    }
}
