<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Dominios\Rutas\Enums\EstadoCobertura;
use App\Dominios\Rutas\Enums\MotivoCobertura;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cobertura temporal de una ruta por un gestor volante (ausencia del gestor fijo).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $ruta_id
 * @property int|null $gestor_titular_id
 * @property int $gestor_volante_id
 * @property int|null $sucursal_volante_id
 * @property bool $entre_sucursales
 * @property MotivoCobertura $motivo
 * @property string|null $detalle
 * @property CarbonImmutable $desde
 * @property CarbonImmutable|null $hasta
 * @property EstadoCobertura $estado
 * @property int $solicitada_por
 * @property int|null $autorizada_por
 * @property CarbonImmutable|null $autorizada_en
 * @property int|null $finalizada_por
 * @property CarbonImmutable|null $finalizada_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Ruta $ruta
 */
class CoberturaRuta extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'coberturas_ruta';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'motivo' => MotivoCobertura::class,
            'estado' => EstadoCobertura::class,
            'entre_sucursales' => 'boolean',
            'desde' => 'datetime',
            'hasta' => 'datetime',
            'autorizada_en' => 'datetime',
            'finalizada_en' => 'datetime',
        ];
    }

    /** Autorizada, programada/activa y con el instante dentro de [desde, hasta). */
    public function vigenteEn(DateTimeInterface $instante): bool
    {
        return $this->autorizada_por !== null && $this->estado->vigenteOProgramada()
            && $this->desde->lessThanOrEqualTo($instante) && ($this->hasta === null || $this->hasta->greaterThan($instante));
    }

    /** Estado efectivo para mostrar (programada pasa a activa al llegar `desde`). */
    public function estadoEfectivo(DateTimeInterface $instante): EstadoCobertura
    {
        if ($this->estado === EstadoCobertura::Programada && $this->autorizada_por !== null && $this->desde->lessThanOrEqualTo($instante)) {
            return $this->hasta !== null && $this->hasta->lessThanOrEqualTo($instante) ? EstadoCobertura::Finalizada : EstadoCobertura::Activa;
        }

        return $this->estado;
    }

    /** @return BelongsTo<Ruta, $this> */
    public function ruta(): BelongsTo
    {
        return $this->belongsTo(Ruta::class);
    }
}
