<?php

namespace App\Dominios\Personas\Modelos;

use App\Dominios\Personas\Servicios\HasherPii;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Datos de persona física. CURP/RFC cifrados (cast encrypted) + hash HMAC por empresa.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $persona_id
 * @property string $nombres
 * @property string $primer_apellido
 * @property string|null $segundo_apellido
 * @property Carbon|null $fecha_nacimiento
 * @property string|null $sexo
 * @property string|null $curp_cifrado
 * @property string|null $curp_hash
 * @property string|null $rfc_cifrado
 * @property string|null $rfc_hash
 * @property string $nacionalidad
 * @property string|null $estado_civil
 * @property string|null $ocupacion
 * @property string|null $actividad_economica
 * @property BigDecimal|null $ingresos_mensuales
 * @property BigDecimal|null $egresos_mensuales
 */
class PersonaFisica extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'personas_fisicas';

    protected $guarded = ['id', 'empresa_id', 'curp_hash', 'rfc_hash'];

    protected $hidden = ['curp_cifrado', 'rfc_cifrado', 'curp_hash', 'rfc_hash'];

    protected function casts(): array
    {
        return [
            'fecha_nacimiento' => 'date',
            'curp_cifrado' => 'encrypted',
            'rfc_cifrado' => 'encrypted',
            'ingresos_mensuales' => CastDecimal::class.':2',
            'egresos_mensuales' => CastDecimal::class.':2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (PersonaFisica $fisica): void {
            // 'saving' corre antes que 'creating' (donde PerteneceAEmpresa fija empresa_id).
            $empresaId = $fisica->empresa_id ?? app(ContextoEmpresa::class)->idRequerido();
            $hasher = app(HasherPii::class);
            if ($fisica->isDirty('curp_cifrado')) {
                $curp = $fisica->curp_cifrado !== null ? HasherPii::normalizar($fisica->curp_cifrado) : null;
                $fisica->curp_cifrado = $curp ?: null;
                $fisica->curp_hash = $curp ? $hasher->hash('curp', $curp, $empresaId) : null;
            }
            if ($fisica->isDirty('rfc_cifrado')) {
                $rfc = $fisica->rfc_cifrado !== null ? HasherPii::normalizar($fisica->rfc_cifrado) : null;
                $fisica->rfc_cifrado = $rfc ?: null;
                $fisica->rfc_hash = $rfc ? $hasher->hash('rfc', $rfc, $empresaId) : null;
            }
        });
    }

    public function nombreCompleto(): string
    {
        return trim(implode(' ', array_filter([$this->nombres, $this->primer_apellido, $this->segundo_apellido])));
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
