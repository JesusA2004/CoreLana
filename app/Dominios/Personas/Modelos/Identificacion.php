<?php

namespace App\Dominios\Personas\Modelos;

use App\Dominios\Personas\Servicios\HasherPii;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $persona_id
 * @property string $tipo
 * @property string $numero_cifrado
 * @property string $numero_hash
 * @property string|null $emisor
 * @property Carbon|null $vigente_hasta
 * @property bool $principal
 */
class Identificacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'identificaciones';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'numero_hash'];

    protected $hidden = ['numero_cifrado', 'numero_hash'];

    protected function casts(): array
    {
        return [
            'numero_cifrado' => 'encrypted',
            'emitida_en' => 'date',
            'vigente_hasta' => 'date',
            'principal' => 'boolean',
            'verificada_en' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Identificacion $id): void {
            if ($id->isDirty('numero_cifrado')) {
                $empresaId = $id->empresa_id ?? app(ContextoEmpresa::class)->idRequerido();
                $id->numero_hash = app(HasherPii::class)->hash('identificacion:'.$id->tipo, $id->numero_cifrado, $empresaId);
            }
        });
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
