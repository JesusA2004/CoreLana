<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Modelos;

use App\Dominios\Reportes\Enums\EstadoSolicitudReporte;
use App\Dominios\Reportes\Enums\FormatoReporte;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Solicitud de reporte asíncrono (cola `reportes`).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $tipo_reporte
 * @property int|null $vista_id
 * @property array<string, mixed> $parametros
 * @property array<string, mixed> $diseno
 * @property string $huella
 * @property FormatoReporte $formato
 * @property EstadoSolicitudReporte $estado
 * @property int $procesados
 * @property int|null $total
 * @property int $solicitado_por
 * @property string $conexion_lectura
 * @property string|null $disco
 * @property string|null $archivo_ruta
 * @property string|null $nombre_archivo
 * @property int|null $archivo_tamano
 * @property string|null $archivo_sha256
 * @property int $intentos
 * @property CarbonImmutable|null $iniciado_en
 * @property CarbonImmutable|null $latido_en
 * @property CarbonImmutable|null $completado_en
 * @property CarbonImmutable|null $cancelacion_solicitada_en
 * @property CarbonImmutable|null $cancelado_en
 * @property int|null $cancelado_por
 * @property CarbonImmutable|null $expira_en
 * @property string|null $error
 * @property int|null $corte_id
 * @property array<string, int>|null $versiones_kpi
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class SolicitudReporte extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'solicitudes_reporte';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'vista_id' => 'integer',
            'parametros' => 'array',
            'diseno' => 'array',
            'formato' => FormatoReporte::class,
            'estado' => EstadoSolicitudReporte::class,
            'procesados' => 'integer',
            'total' => 'integer',
            'solicitado_por' => 'integer',
            'archivo_tamano' => 'integer',
            'intentos' => 'integer',
            'iniciado_en' => 'immutable_datetime',
            'latido_en' => 'immutable_datetime',
            'completado_en' => 'immutable_datetime',
            'cancelacion_solicitada_en' => 'immutable_datetime',
            'cancelado_en' => 'immutable_datetime',
            'cancelado_por' => 'integer',
            'expira_en' => 'immutable_datetime',
            'corte_id' => 'integer',
            'versiones_kpi' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function porcentaje(): ?float
    {
        if ($this->estado === EstadoSolicitudReporte::Completado) {
            return 100.0;
        }
        if ($this->total === null || $this->total === 0) {
            return null;
        }

        return round(min(100, $this->procesados * 100 / $this->total), 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'uuid' => $this->uuid,
            'tipo_reporte' => $this->tipo_reporte,
            'formato' => $this->formato->value,
            'estado' => $this->estado->value,
            'parametros' => $this->parametros,
            'procesados' => $this->procesados,
            'total' => $this->total,
            'porcentaje' => $this->porcentaje(),
            'nombre_archivo' => $this->nombre_archivo,
            'tamano_bytes' => $this->archivo_tamano,
            'sha256' => $this->archivo_sha256,
            'error' => $this->error,
            'solicitado_en' => $this->created_at->toIso8601String(),
            'iniciado_en' => $this->iniciado_en?->toIso8601String(),
            'completado_en' => $this->completado_en?->toIso8601String(),
            'expira_en' => $this->expira_en?->toIso8601String(),
            'cancelacion_solicitada' => $this->cancelacion_solicitada_en !== null,
        ];
    }
}
