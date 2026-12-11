<?php

namespace App\Dominios\Personas\Modelos;

use App\Dominios\Personas\Enums\AlcanceBloqueo;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Bloqueo de persona. Nunca se borra (trigger); se levanta con motivo y autor.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $persona_id
 * @property TipoBloqueo $tipo
 * @property string $motivo
 * @property AlcanceBloqueo $alcance
 * @property int|null $corporativo_id
 * @property string|null $hash_corporativo
 * @property list<string>|null $operaciones
 * @property Carbon $vigente_desde
 * @property Carbon|null $vigente_hasta
 * @property string $origen
 * @property string|null $referencia_tipo
 * @property string|null $referencia_uuid
 * @property int|null $autorizado_por
 * @property Carbon|null $levantado_en
 * @property int|null $levantado_por
 * @property string|null $motivo_levantamiento
 */
class BloqueoPersona extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'bloqueos_personas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['hash_corporativo'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoBloqueo::class,
            'alcance' => AlcanceBloqueo::class,
            'operaciones' => 'array',
            'vigente_desde' => 'datetime',
            'vigente_hasta' => 'datetime',
            'levantado_en' => 'datetime',
        ];
    }

    /**
     * Vigentes en el instante dado: iniciados, no expirados y no levantados.
     *
     * @param  Builder<BloqueoPersona>  $query
     * @return Builder<BloqueoPersona>
     */
    public function scopeVigentes(Builder $query, ?Carbon $en = null): Builder
    {
        $en ??= Carbon::now();

        return $query->whereNull('levantado_en')
            ->where('vigente_desde', '<=', $en)
            ->where(fn (Builder $q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $en));
    }

    public function aplicaA(string $operacion): bool
    {
        return $this->operaciones === null || in_array($operacion, $this->operaciones, true);
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
