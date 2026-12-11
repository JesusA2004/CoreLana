<?php

namespace App\Dominios\Personas\Modelos;

use App\Dominios\Personas\Servicios\HasherPii;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Persona moral. Representantes legales vía relaciones_personas (tipo representante_legal).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $persona_id
 * @property string $razon_social
 * @property string|null $nombre_comercial
 * @property string|null $rfc_cifrado
 * @property string|null $rfc_hash
 * @property Carbon|null $fecha_constitucion
 */
class PersonaMoral extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'personas_morales';

    protected $guarded = ['id', 'empresa_id', 'rfc_hash'];

    protected $hidden = ['rfc_cifrado', 'rfc_hash'];

    protected function casts(): array
    {
        return [
            'fecha_constitucion' => 'date',
            'rfc_cifrado' => 'encrypted',
            'ingresos_mensuales' => CastDecimal::class.':2',
            'egresos_mensuales' => CastDecimal::class.':2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (PersonaMoral $moral): void {
            if ($moral->isDirty('rfc_cifrado')) {
                $empresaId = $moral->empresa_id ?? app(ContextoEmpresa::class)->idRequerido();
                $rfc = $moral->rfc_cifrado !== null ? HasherPii::normalizar($moral->rfc_cifrado) : null;
                $moral->rfc_cifrado = $rfc ?: null;
                $moral->rfc_hash = $rfc ? app(HasherPii::class)->hash('rfc', $rfc, $empresaId) : null;
            }
        });
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
