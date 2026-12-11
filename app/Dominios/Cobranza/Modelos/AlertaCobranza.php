<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Modelos;

use App\Dominios\Cobranza\Enums\TipoAlertaCobranza;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Alerta de cobranza (inmutable).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property TipoAlertaCobranza $tipo
 * @property string $clave_unica
 * @property int|null $credito_id
 * @property int|null $gestor_id
 * @property int|null $sucursal_id
 * @property int|null $umbral_dias
 * @property string $descripcion
 * @property array<string, mixed> $datos
 * @property list<string> $destinatarios
 * @property CarbonImmutable $fecha_negocio
 * @property CarbonImmutable $generada_en
 */
class AlertaCobranza extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'alertas_cobranza';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoAlertaCobranza::class,
            'datos' => 'array', 'destinatarios' => 'array',
            'fecha_negocio' => 'date', 'generada_en' => 'datetime',
        ];
    }
}
