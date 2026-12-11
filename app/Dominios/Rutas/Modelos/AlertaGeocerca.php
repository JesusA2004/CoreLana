<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Dominios\Rutas\Enums\EstadoAlerta;
use App\Dominios\Rutas\Enums\TipoAlerta;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Alerta de rastreo: salida de la ruta permitida o inconsistencia (velocidad imposible, ubicación
 * simulada, inactividad). Una abierta por jornada y tipo; las repeticiones suman `ocurrencias`.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $jornada_id
 * @property int $ruta_id
 * @property int $sucursal_id
 * @property int|null $nodo_id
 * @property int $usuario_id
 * @property TipoAlerta $tipo
 * @property EstadoAlerta $estado
 * @property CarbonImmutable $abierta_en
 * @property CarbonImmutable|null $cerrada_en
 * @property string|null $motivo_cierre
 * @property string|null $precision_metros
 * @property string|null $distancia_metros
 * @property string|null $distancia_maxima_metros
 * @property string|null $tolerancia_aplicada_metros
 * @property int $puntos_fuera
 * @property int $ocurrencias
 * @property CarbonImmutable $ultimo_evento_en
 * @property array{gestor?: list<string>, supervisores?: list<string>} $destinatarios
 * @property array<string, mixed>|null $detalles
 * @property int|null $atendida_por
 * @property CarbonImmutable|null $atendida_en
 * @property string|null $nota_atencion
 * @property-read JornadaCampo $jornada
 * @property-read Ruta $ruta
 * @property-read User $usuario
 */
class AlertaGeocerca extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'alertas_geocerca';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['ubicacion', 'ubicacion_cierre'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoAlerta::class,
            'estado' => EstadoAlerta::class,
            'abierta_en' => 'datetime',
            'cerrada_en' => 'datetime',
            'ultimo_evento_en' => 'datetime',
            'atendida_en' => 'datetime',
            'destinatarios' => 'array',
            'detalles' => 'array',
            'puntos_fuera' => 'integer',
            'ocurrencias' => 'integer',
        ];
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $this->sucursal_id, nodoId: $this->nodo_id);
    }

    /** @return BelongsTo<JornadaCampo, $this> */
    public function jornada(): BelongsTo
    {
        return $this->belongsTo(JornadaCampo::class, 'jornada_id');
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
