<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Historial inmutable de transiciones de estado del crédito.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $credito_id
 * @property string|null $estado_anterior
 * @property string $estado_nuevo
 * @property string|null $subestatus
 * @property string $motivo
 * @property int|null $usuario_id
 * @property CarbonImmutable|null $fecha_valor
 * @property array<string, mixed>|null $metadatos
 * @property CarbonImmutable $ocurrido_en
 */
class HistorialEstadoCredito extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'historial_estado_credito';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['fecha_valor' => 'date', 'metadatos' => 'array', 'ocurrido_en' => 'datetime'];
    }
}
