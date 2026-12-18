<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Modelos;

use App\Dominios\Revisiones\Enums\EstadoCasoRevision;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Caso de la bandeja de revisiones: índice de un pendiente de otro dominio (la verdad sigue en el dueño).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $tipo
 * @property string $fuente_uuid
 * @property int|null $sucursal_id
 * @property int|null $ruta_id
 * @property BigDecimal|null $monto
 * @property int $prioridad
 * @property string $motivo
 * @property string $resumen
 * @property int|null $generado_por
 * @property list<int> $involucrados
 * @property CarbonImmutable $ocurrido_en
 * @property EstadoCasoRevision $estado
 * @property int|null $asignado_a
 * @property CarbonImmutable|null $asignado_en
 * @property CarbonImmutable $vence_en
 * @property int $nivel_escalamiento
 * @property CarbonImmutable|null $escalado_en
 * @property int|null $resuelto_por
 * @property CarbonImmutable|null $resuelto_en
 * @property string|null $accion_resolucion
 * @property string|null $motivo_descarte
 * @property array<string, string> $referencias
 * @property CarbonImmutable $sincronizado_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CasoRevision extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'casos_revision';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'sucursal_id' => 'integer',
            'ruta_id' => 'integer',
            'monto' => CastDecimal::class.':2',
            'prioridad' => 'integer',
            'generado_por' => 'integer',
            'involucrados' => 'array',
            'ocurrido_en' => 'immutable_datetime',
            'estado' => EstadoCasoRevision::class,
            'asignado_a' => 'integer',
            'asignado_en' => 'immutable_datetime',
            'vence_en' => 'immutable_datetime',
            'nivel_escalamiento' => 'integer',
            'escalado_en' => 'immutable_datetime',
            'resuelto_por' => 'integer',
            'resuelto_en' => 'immutable_datetime',
            'referencias' => 'array',
            'sincronizado_en' => 'immutable_datetime',
        ];
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $this->sucursal_id);
    }

    /** @return list<int> */
    public function excluidosDeResolver(): array
    {
        return array_values(array_unique(array_filter([$this->generado_por, ...array_map('intval', $this->involucrados)], fn ($v) => $v !== null)));
    }

    public function vencido(?CarbonImmutable $ahora = null): bool
    {
        return $this->estado->vigente() && $this->vence_en->lessThanOrEqualTo($ahora ?? CarbonImmutable::now());
    }
}
