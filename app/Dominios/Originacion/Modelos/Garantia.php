<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Personas\Modelos\Documento;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property string $tipo
 * @property string $descripcion
 * @property BigDecimal $valor_estimado
 * @property BigDecimal|null $valor_avaluo
 * @property string $moneda
 * @property int|null $propietario_persona_id
 * @property bool $vigente
 * @property int|null $registrado_por
 */
class Garantia extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'garantias';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'valor_estimado' => CastDecimal::class.':2',
            'valor_avaluo' => CastDecimal::class.':2',
            'vigente' => 'boolean',
        ];
    }

    /** @return BelongsToMany<Documento, $this> */
    public function documentos(): BelongsToMany
    {
        return $this->belongsToMany(Documento::class, 'garantias_documentos', 'garantia_id', 'documento_id')
            ->withPivot('empresa_id');
    }
}
