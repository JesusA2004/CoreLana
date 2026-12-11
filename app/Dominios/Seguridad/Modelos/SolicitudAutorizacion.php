<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Modelos;

use App\Dominios\Seguridad\Enums\EstadoSolicitudAutorizacion;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Solicitud de autorización dual (maker-checker) genérica.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $permiso
 * @property string|null $descripcion
 * @property string|null $recurso_tipo
 * @property int|null $recurso_id
 * @property string $hash_carga
 * @property array<string, mixed> $carga
 * @property BigDecimal|null $monto
 * @property string|null $moneda
 * @property int|null $region_id
 * @property int|null $zona_id
 * @property int|null $sucursal_id
 * @property int|null $nodo_operativo_id
 * @property int|null $caja_id
 * @property int $solicitante_id
 * @property int $aprobaciones_requeridas
 * @property int $aprobaciones_obtenidas
 * @property EstadoSolicitudAutorizacion $estado
 * @property CarbonImmutable $expira_en
 * @property CarbonImmutable|null $resuelta_en
 * @property CarbonImmutable|null $ejecutada_en
 * @property string|null $motivo_resolucion
 */
class SolicitudAutorizacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'solicitudes_autorizacion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'carga' => 'array',
            'monto' => CastDecimal::class.':2',
            'estado' => EstadoSolicitudAutorizacion::class,
            'expira_en' => 'datetime',
            'resuelta_en' => 'datetime',
            'ejecutada_en' => 'datetime',
            'aprobaciones_requeridas' => 'integer',
            'aprobaciones_obtenidas' => 'integer',
        ];
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, $this->region_id, $this->zona_id, $this->sucursal_id, $this->nodo_operativo_id, $this->caja_id);
    }

    public function tieneAmbitoEspecifico(): bool
    {
        return $this->region_id !== null || $this->zona_id !== null || $this->sucursal_id !== null
            || $this->nodo_operativo_id !== null || $this->caja_id !== null;
    }

    /**
     * @return HasMany<AprobacionAutorizacion, $this>
     */
    public function aprobaciones(): HasMany
    {
        return $this->hasMany(AprobacionAutorizacion::class);
    }
}
