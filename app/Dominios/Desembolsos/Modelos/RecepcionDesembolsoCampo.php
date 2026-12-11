<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Dominios\Desembolsos\Enums\EstadoRecepcionCampo;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Entrega de efectivo capturada por el gestor en campo, persistida ANTES de validarla (ADR 0006).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $uuid_operacion
 * @property string $solicitud_desembolso_uuid
 * @property int|null $solicitud_desembolso_id
 * @property int $gestor_usuario_id
 * @property CarbonImmutable $fecha_entrega
 * @property BigDecimal $monto_entregado
 * @property int|null $ruta_id
 * @property int|null $cobertura_id
 * @property array<string, mixed> $metadatos
 * @property EstadoRecepcionCampo $estado
 * @property list<array{codigo: string, mensaje: string}> $observaciones
 * @property int|null $desembolso_id
 * @property int $intentos
 */
class RecepcionDesembolsoCampo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'recepciones_desembolso_campo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'solicitud_desembolso_id' => 'integer',
            'gestor_usuario_id' => 'integer',
            'ruta_id' => 'integer',
            'cobertura_id' => 'integer',
            'desembolso_id' => 'integer',
            'intentos' => 'integer',
            'fecha_entrega' => 'immutable_date',
            'monto_entregado' => CastDecimal::class.':2',
            'metadatos' => 'array',
            'estado' => EstadoRecepcionCampo::class,
            'observaciones' => 'array',
        ];
    }
}
