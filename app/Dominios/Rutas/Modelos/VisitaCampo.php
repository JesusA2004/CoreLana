<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Rutas\Enums\EstadoVisita;
use App\Dominios\Rutas\Enums\ResultadoVisita;
use App\Dominios\Rutas\Enums\TipoVisita;
use App\Dominios\Rutas\Enums\ValidacionUbicacion;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Visita de campo planeada o realizada. La ubicación es evidencia con banderas, no prueba infalible.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $usuario_id
 * @property int|null $jornada_id
 * @property int|null $ruta_id
 * @property int|null $punto_ruta_id
 * @property int $sucursal_id
 * @property int|null $cliente_id
 * @property int|null $domicilio_id
 * @property TipoVisita $tipo
 * @property EstadoVisita $estado
 * @property string|null $referencia_tipo
 * @property int|null $referencia_id
 * @property CarbonImmutable|null $programada_para
 * @property string|null $ventana_inicio
 * @property string|null $ventana_fin
 * @property ResultadoVisita|null $resultado
 * @property string|null $notas
 * @property string|null $precision_metros
 * @property string|null $distancia_domicilio_metros
 * @property string|null $radio_validacion_metros
 * @property ValidacionUbicacion|null $validacion_ubicacion
 * @property bool $simulada
 * @property bool $offline
 * @property string|null $lote_sincronizacion
 * @property CarbonImmutable|null $capturado_en
 * @property CarbonImmutable|null $recibido_en
 * @property int|null $planeada_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Cliente|null $cliente
 * @property-read Ruta|null $ruta
 * @property-read JornadaCampo|null $jornada
 * @property-read User $usuario
 */
class VisitaCampo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'visitas_campo';

    protected $guarded = ['id', 'empresa_id'];

    protected $hidden = ['ubicacion'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoVisita::class,
            'estado' => EstadoVisita::class,
            'resultado' => ResultadoVisita::class,
            'validacion_ubicacion' => ValidacionUbicacion::class,
            'programada_para' => 'date',
            'capturado_en' => 'datetime',
            'recibido_en' => 'datetime',
            'simulada' => 'boolean',
            'offline' => 'boolean',
        ];
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $this->sucursal_id);
    }

    /** @return BelongsTo<Cliente, $this> */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /** @return BelongsTo<Ruta, $this> */
    public function ruta(): BelongsTo
    {
        return $this->belongsTo(Ruta::class);
    }

    /** @return BelongsTo<JornadaCampo, $this> */
    public function jornada(): BelongsTo
    {
        return $this->belongsTo(JornadaCampo::class, 'jornada_id');
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /** @return HasMany<Evidencia, $this> */
    public function evidencias(): HasMany
    {
        return $this->hasMany(Evidencia::class, 'visita_campo_id');
    }
}
