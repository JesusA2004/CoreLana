<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Versión publicada de una plantilla (inmutable: trigger corelana_prohibir_modificacion).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $plantilla_id
 * @property int $version
 * @property int $ancho_papel
 * @property array<string, mixed> $diseno
 * @property string $hash_diseno
 * @property list<string> $recursos
 * @property CarbonImmutable $vigente_desde
 * @property int|null $restaurada_de
 * @property int|null $publicada_por
 * @property CarbonImmutable $publicada_en
 * @property-read PlantillaTicket $plantilla
 */
class VersionPlantillaTicket extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'versiones_plantilla_ticket';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'ancho_papel' => 'integer',
            'diseno' => 'array',
            'recursos' => 'array',
            'restaurada_de' => 'integer',
            'vigente_desde' => 'immutable_datetime',
            'publicada_en' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PlantillaTicket, $this> */
    public function plantilla(): BelongsTo
    {
        return $this->belongsTo(PlantillaTicket::class, 'plantilla_id');
    }
}
