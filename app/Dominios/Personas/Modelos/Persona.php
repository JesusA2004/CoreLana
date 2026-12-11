<?php

namespace App\Dominios\Personas\Modelos;

use App\Dominios\Personas\Enums\EstadoPersona;
use App\Dominios\Personas\Enums\TipoPersona;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Database\Factories\PersonaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Persona (party). Existe una sola vez por empresa; los roles cuelgan de ella.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property TipoPersona $tipo
 * @property string $nombre_completo
 * @property string $nombre_completo_busqueda
 * @property EstadoPersona $estado
 * @property Carbon|null $fusionada_en
 * @property int|null $persona_destino_id
 * @property int|null $creado_por
 * @property-read PersonaFisica|null $fisica
 * @property-read PersonaMoral|null $moral
 * @property-read Cliente|null $cliente
 * @property-read Colaborador|null $colaborador
 */
class Persona extends Model
{
    /** @use HasFactory<PersonaFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'personas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoPersona::class,
            'estado' => EstadoPersona::class,
            'fusionada_en' => 'datetime',
        ];
    }

    /** @return HasOne<PersonaFisica, $this> */
    public function fisica(): HasOne
    {
        return $this->hasOne(PersonaFisica::class);
    }

    /** @return HasOne<PersonaMoral, $this> */
    public function moral(): HasOne
    {
        return $this->hasOne(PersonaMoral::class);
    }

    /** @return HasOne<Cliente, $this> */
    public function cliente(): HasOne
    {
        return $this->hasOne(Cliente::class);
    }

    /** @return HasOne<Colaborador, $this> */
    public function colaborador(): HasOne
    {
        return $this->hasOne(Colaborador::class);
    }

    /** @return HasMany<Domicilio, $this> */
    public function domicilios(): HasMany
    {
        return $this->hasMany(Domicilio::class);
    }

    /** @return HasMany<Contacto, $this> */
    public function contactos(): HasMany
    {
        return $this->hasMany(Contacto::class);
    }

    /** @return HasMany<Identificacion, $this> */
    public function identificaciones(): HasMany
    {
        return $this->hasMany(Identificacion::class);
    }

    /** @return HasMany<Documento, $this> */
    public function documentos(): HasMany
    {
        return $this->hasMany(Documento::class);
    }

    /** @return HasMany<BloqueoPersona, $this> */
    public function bloqueos(): HasMany
    {
        return $this->hasMany(BloqueoPersona::class);
    }

    /** @return HasMany<Consentimiento, $this> */
    public function consentimientos(): HasMany
    {
        return $this->hasMany(Consentimiento::class);
    }

    /** @return BelongsTo<Persona, $this> */
    public function personaDestino(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_destino_id');
    }

    public function estaFusionada(): bool
    {
        return $this->estado === EstadoPersona::Fusionada;
    }

    protected static function newFactory(): PersonaFactory
    {
        return PersonaFactory::new();
    }
}
