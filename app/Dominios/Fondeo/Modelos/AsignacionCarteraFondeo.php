<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Modelos;

use App\Dominios\Fondeo\Enums\EstadoAsignacionCartera;
use App\Dominios\Fondeo\Enums\TipoAsignacionCartera;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Crédito asignado (o cedido en garantía) a una fuente de fondeo. `credito_id` sin FK hasta que exista
 * la tabla `creditos` (dominio Créditos). Un crédito tiene a lo más una asignación activa (índice parcial).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $fuente_fondeo_id
 * @property int|null $linea_fondeo_id
 * @property int $credito_id
 * @property TipoAsignacionCartera $tipo
 * @property int|null $producto_crediticio_id
 * @property int|null $sucursal_id
 * @property int|null $cliente_id
 * @property BigDecimal $monto_asignado
 * @property CarbonImmutable $fecha_asignacion
 * @property CarbonImmutable|null $fecha_liberacion
 * @property string|null $motivo_liberacion
 * @property EstadoAsignacionCartera $estado
 * @property int|null $asignado_por
 * @property int|null $liberado_por
 * @property-read FuenteFondeo $fuente
 */
class AsignacionCarteraFondeo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'asignaciones_cartera_fondeo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoAsignacionCartera::class,
            'estado' => EstadoAsignacionCartera::class,
            'monto_asignado' => CastDecimal::class.':2',
            'fecha_asignacion' => 'immutable_date',
            'fecha_liberacion' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<FuenteFondeo, $this> */
    public function fuente(): BelongsTo
    {
        return $this->belongsTo(FuenteFondeo::class, 'fuente_fondeo_id');
    }
}
