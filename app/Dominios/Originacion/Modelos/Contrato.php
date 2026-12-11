<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Originacion\Enums\EstadoContrato;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Contrato generado (PDF con hash SHA-256). Documento, hash y referencias inmutables (trigger);
 * solo cambia estado (generado → firmado | cancelado).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $numero_contrato
 * @property int $solicitud_credito_id
 * @property int $condiciones_aprobadas_id
 * @property int $plantilla_contrato_id
 * @property string $version_plantilla
 * @property bool $plantilla_ejemplo
 * @property string|null $numero_reca
 * @property int $documento_generado_id
 * @property string $hash_sha256
 * @property string $disco
 * @property string $ruta
 * @property EstadoContrato $estado
 * @property int $generado_por
 * @property CarbonImmutable $generado_en
 * @property CarbonImmutable|null $firmado_en
 * @property CarbonImmutable|null $cancelado_en
 * @property string|null $motivo_cancelacion
 * @property-read SolicitudCredito $solicitud
 */
class Contrato extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'contratos';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'numero_contrato'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoContrato::class,
            'plantilla_ejemplo' => 'boolean',
            'generado_en' => 'datetime',
            'firmado_en' => 'datetime',
            'cancelado_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<SolicitudCredito, $this> */
    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudCredito::class, 'solicitud_credito_id');
    }

    /** @return HasMany<FirmaContrato, $this> */
    public function firmas(): HasMany
    {
        return $this->hasMany(FirmaContrato::class, 'contrato_id');
    }
}
