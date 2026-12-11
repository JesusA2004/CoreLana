<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Dominios\Rutas\Enums\TipoEvidencia;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Evidencia (foto/firma/documento) guardada en empresas/{uuid}/evidencias/... Inmutable (trigger).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $visita_campo_id
 * @property string|null $vinculo_tipo
 * @property int|null $vinculo_id
 * @property TipoEvidencia $tipo
 * @property string $disco
 * @property string $ruta
 * @property string $mime
 * @property int $tamano_bytes
 * @property string $hash_sha256
 * @property string|null $precision_metros
 * @property CarbonImmutable|null $capturado_en
 * @property bool $offline
 * @property int $subido_por
 * @property CarbonImmutable|null $created_at
 * @property-read VisitaCampo|null $visita
 */
class Evidencia extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'evidencias';

    protected $guarded = ['id', 'empresa_id'];

    protected $hidden = ['ubicacion', 'disco', 'ruta'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoEvidencia::class,
            'tamano_bytes' => 'integer',
            'capturado_en' => 'datetime',
            'offline' => 'boolean',
        ];
    }

    /** @return BelongsTo<VisitaCampo, $this> */
    public function visita(): BelongsTo
    {
        return $this->belongsTo(VisitaCampo::class, 'visita_campo_id');
    }
}
