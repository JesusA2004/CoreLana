<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Dominios\Rutas\Enums\EstadoGeocercaJornada;
use App\Dominios\Rutas\Enums\EstadoJornada;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Jornada de campo: periodo en el que el rastreo está permitido (con aviso de privacidad aceptado).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $usuario_id
 * @property int $ruta_id
 * @property int $sucursal_id
 * @property int|null $nodo_id
 * @property int|null $dispositivo_id
 * @property int|null $cobertura_id
 * @property EstadoJornada $estado
 * @property CarbonImmutable $inicio_en
 * @property CarbonImmutable|null $fin_en
 * @property string|null $precision_inicio_metros
 * @property string|null $precision_fin_metros
 * @property string $aviso_privacidad_version
 * @property CarbonImmutable $aviso_aceptado_en
 * @property int|null $cerrada_por
 * @property string|null $motivo_cierre
 * @property string|null $distancia_recorrida_metros
 * @property int|null $tiempo_activo_segundos
 * @property int|null $visitas_realizadas
 * @property int $puntos_registrados
 * @property EstadoGeocercaJornada $estado_geocerca
 * @property int $puntos_fuera_consecutivos
 * @property CarbonImmutable|null $fuera_desde
 * @property CarbonImmutable|null $evaluado_hasta
 * @property CarbonImmutable|null $ultimo_punto_en
 * @property string|null $ultimo_punto_precision_metros
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Ruta $ruta
 * @property-read User $usuario
 */
class JornadaCampo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'jornadas_campo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['ubicacion_inicio', 'ubicacion_fin', 'ultimo_punto'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoJornada::class,
            'estado_geocerca' => EstadoGeocercaJornada::class,
            'inicio_en' => 'datetime',
            'fin_en' => 'datetime',
            'aviso_aceptado_en' => 'datetime',
            'fuera_desde' => 'datetime',
            'evaluado_hasta' => 'datetime',
            'ultimo_punto_en' => 'datetime',
            'puntos_registrados' => 'integer',
            'puntos_fuera_consecutivos' => 'integer',
            'tiempo_activo_segundos' => 'integer',
            'visitas_realizadas' => 'integer',
        ];
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $this->sucursal_id, nodoId: $this->nodo_id);
    }

    public function abierta(): bool
    {
        return $this->estado === EstadoJornada::Abierta;
    }

    /** @return BelongsTo<Ruta, $this> */
    public function ruta(): BelongsTo
    {
        return $this->belongsTo(Ruta::class);
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
