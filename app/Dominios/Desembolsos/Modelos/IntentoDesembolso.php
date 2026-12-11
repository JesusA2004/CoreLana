<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Dominios\Desembolsos\Enums\EstadoIntentoDesembolso;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Envío al banco (SPEI por API, layout o documento). Resúmenes sin CLABE completa ni credenciales.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_desembolso_id
 * @property int $numero
 * @property string $canal
 * @property string $proveedor
 * @property string $referencia_envio
 * @property BigDecimal $monto
 * @property EstadoIntentoDesembolso $estado
 * @property string|null $clave_rastreo
 * @property string|null $motivo_rechazo
 * @property array<string, mixed> $solicitud_resumen
 * @property array<string, mixed>|null $respuesta_resumen
 * @property int|null $lote_dispersion_id
 * @property int|null $enviado_por
 * @property CarbonImmutable $enviado_en
 * @property CarbonImmutable|null $resuelto_en
 */
class IntentoDesembolso extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'intentos_desembolso';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'solicitud_desembolso_id' => 'integer',
            'numero' => 'integer',
            'lote_dispersion_id' => 'integer',
            'enviado_por' => 'integer',
            'monto' => CastDecimal::class.':2',
            'estado' => EstadoIntentoDesembolso::class,
            'solicitud_resumen' => 'array',
            'respuesta_resumen' => 'array',
            'enviado_en' => 'immutable_datetime',
            'resuelto_en' => 'immutable_datetime',
        ];
    }
}
