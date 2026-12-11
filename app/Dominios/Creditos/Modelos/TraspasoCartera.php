<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Dominios\Creditos\Enums\CriterioTraspaso;
use App\Dominios\Creditos\Enums\EstadoTraspaso;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Traspaso de cartera entre gestores/rutas (con autorización y ejecución por lotes en cola).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int|null $origen_usuario_id
 * @property int|null $origen_ruta_id
 * @property int $destino_usuario_id
 * @property int|null $destino_ruta_id
 * @property int|null $sucursal_id
 * @property CriterioTraspaso $criterio
 * @property array<string, mixed>|null $filtro
 * @property list<string>|null $seleccion
 * @property string $tipo_motivo
 * @property string $motivo
 * @property EstadoTraspaso $estado
 * @property int $total_creditos
 * @property int $procesados
 * @property int $omitidos
 * @property int $creado_por
 * @property CarbonImmutable|null $validado_en
 * @property int|null $autorizado_por
 * @property CarbonImmutable|null $autorizado_en
 * @property CarbonImmutable|null $iniciado_en
 * @property CarbonImmutable|null $ejecutado_en
 * @property string|null $error
 * @property CarbonImmutable|null $created_at
 */
class TraspasoCartera extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'traspasos_cartera';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'criterio' => CriterioTraspaso::class, 'estado' => EstadoTraspaso::class,
            'filtro' => 'array', 'seleccion' => 'array',
            'total_creditos' => 'integer', 'procesados' => 'integer', 'omitidos' => 'integer',
            'validado_en' => 'datetime', 'autorizado_en' => 'datetime', 'iniciado_en' => 'datetime', 'ejecutado_en' => 'datetime',
        ];
    }
}
