<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Dominios\Organizacion\Modelos\Geocerca;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Rutas\Enums\EstadoRuta;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Database\Factories\Rutas\RutaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ruta de campo. Área permitida = geocerca y/o corredor (trayecto planeado + radio_corredor_metros).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property string $nombre
 * @property string|null $descripcion
 * @property int $sucursal_id
 * @property int|null $nodo_id
 * @property int|null $gestor_titular_id
 * @property int|null $gestor_suplente_id
 * @property list<int> $dias_operacion
 * @property int|null $geocerca_id
 * @property int|null $caja_id
 * @property bool $titular_exclusivo
 * @property string|null $radio_corredor_metros
 * @property string $tolerancia_metros
 * @property string $radio_visita_metros
 * @property EstadoRuta $estado
 * @property int|null $creado_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Sucursal $sucursal
 * @property-read NodoOperativo|null $nodo
 * @property-read Geocerca|null $geocerca
 * @property-read User|null $titular
 * @property-read User|null $suplente
 */
class Ruta extends Model
{
    /** @use HasFactory<RutaFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected static function newFactory(): RutaFactory
    {
        return RutaFactory::new();
    }

    protected $table = 'rutas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['trayecto_planeado', 'corredor'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoRuta::class,
            'dias_operacion' => 'array',
            'titular_exclusivo' => 'boolean',
        ];
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $this->sucursal_id, nodoId: $this->nodo_id);
    }

    public function esGestor(int $usuarioId): bool
    {
        return $this->gestor_titular_id === $usuarioId || $this->gestor_suplente_id === $usuarioId;
    }

    /** @return BelongsTo<Sucursal, $this> */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /** @return BelongsTo<NodoOperativo, $this> */
    public function nodo(): BelongsTo
    {
        return $this->belongsTo(NodoOperativo::class, 'nodo_id');
    }

    /** @return BelongsTo<Geocerca, $this> */
    public function geocerca(): BelongsTo
    {
        return $this->belongsTo(Geocerca::class);
    }

    /** @return BelongsTo<User, $this> */
    public function titular(): BelongsTo
    {
        return $this->belongsTo(User::class, 'gestor_titular_id');
    }

    /** @return BelongsTo<User, $this> */
    public function suplente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'gestor_suplente_id');
    }

    /** @return HasMany<PuntoRuta, $this> */
    public function puntos(): HasMany
    {
        return $this->hasMany(PuntoRuta::class)->orderBy('orden');
    }
}
