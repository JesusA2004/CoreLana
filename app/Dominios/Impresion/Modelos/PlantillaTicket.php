<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Modelos;

use App\Dominios\Impresion\Enums\EstadoPlantilla;
use App\Dominios\Impresion\Enums\TipoComprobante;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Plantilla de ticket: el borrador de trabajo vive en `diseno`; cada publicación crea una
 * VersionPlantillaTicket inmutable. Solo una publicada por (empresa, tipo, sucursal).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property TipoComprobante $tipo_comprobante
 * @property int|null $sucursal_id
 * @property string $nombre
 * @property int $ancho_papel
 * @property EstadoPlantilla $estado
 * @property int $version
 * @property CarbonImmutable|null $vigente_desde
 * @property array<string, mixed> $diseno
 * @property string $hash_diseno
 * @property int|null $creada_por
 * @property int|null $actualizada_por
 * @property int|null $publicada_por
 * @property CarbonImmutable|null $publicada_en
 * @property int|null $archivada_por
 * @property CarbonImmutable|null $archivada_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Sucursal|null $sucursal
 * @property-read VersionPlantillaTicket|null $ultimaVersion
 */
class PlantillaTicket extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'plantillas_ticket';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo_comprobante' => TipoComprobante::class,
            'estado' => EstadoPlantilla::class,
            'ancho_papel' => 'integer',
            'version' => 'integer',
            'diseno' => 'array',
            'vigente_desde' => 'immutable_datetime',
            'publicada_en' => 'immutable_datetime',
            'archivada_en' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Sucursal, $this> */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /** @return HasMany<VersionPlantillaTicket, $this> */
    public function versiones(): HasMany
    {
        return $this->hasMany(VersionPlantillaTicket::class, 'plantilla_id');
    }

    /** @return HasOne<VersionPlantillaTicket, $this> */
    public function ultimaVersion(): HasOne
    {
        return $this->hasOne(VersionPlantillaTicket::class, 'plantilla_id')->latestOfMany('version');
    }
}
