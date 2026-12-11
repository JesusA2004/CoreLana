<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Riesgos\Enums\EstadoCoincidencia;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Coincidencia persona ↔ registro de lista de control. Siempre requiere revisión humana.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $persona_id
 * @property int $lista_control_id
 * @property int $registro_lista_control_id
 * @property BigDecimal $similitud
 * @property list<string> $criterios
 * @property EstadoCoincidencia $estado
 * @property CarbonInterface $detectada_en
 * @property int|null $revisada_por
 * @property CarbonInterface|null $revisada_en
 * @property string|null $comentario_revision
 * @property int|null $bloqueo_persona_id
 * @property-read Persona $persona
 * @property-read ListaControl $lista
 * @property-read RegistroListaControl $registro
 */
class CoincidenciaLista extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'coincidencias_lista';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoCoincidencia::class,
            'criterios' => 'array',
            'similitud' => CastDecimal::class.':4',
            'detectada_en' => 'datetime',
            'revisada_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /** @return BelongsTo<ListaControl, $this> */
    public function lista(): BelongsTo
    {
        return $this->belongsTo(ListaControl::class, 'lista_control_id');
    }

    /** @return BelongsTo<RegistroListaControl, $this> */
    public function registro(): BelongsTo
    {
        return $this->belongsTo(RegistroListaControl::class, 'registro_lista_control_id');
    }
}
