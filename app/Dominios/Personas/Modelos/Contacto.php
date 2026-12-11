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
 * Teléfonos y correos (cifrados + hash para búsqueda exacta / dedupe).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $persona_id
 * @property string $tipo
 * @property string $valor_cifrado
 * @property string $valor_hash
 * @property string|null $etiqueta
 * @property bool $principal
 * @property bool $vigente
 * @property Carbon|null $verificado_en
 */
class Contacto extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'contactos';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'valor_hash'];

    protected $hidden = ['valor_cifrado', 'valor_hash'];

    protected function casts(): array
    {
        return [
            'valor_cifrado' => 'encrypted',
            'principal' => 'boolean',
            'vigente' => 'boolean',
            'verificado_en' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Contacto $c): void {
            if ($c->isDirty('valor_cifrado')) {
                $empresaId = $c->empresa_id ?? app(ContextoEmpresa::class)->idRequerido();
                $c->valor_hash = app(HasherPii::class)->hash('contacto', $c->valor_cifrado, $empresaId);
            }
        });
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
