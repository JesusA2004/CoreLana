<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Modelos;

use App\Dominios\Seguridad\Enums\DecisionAprobacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Voto inmutable (trigger) sobre una solicitud de autorización.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $solicitud_autorizacion_id
 * @property int $aprobador_id
 * @property DecisionAprobacion $decision
 * @property string|null $comentario
 * @property int|null $delegacion_id
 * @property CarbonImmutable $creado_en
 */
class AprobacionAutorizacion extends Model
{
    use PerteneceAEmpresa;

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = null;

    protected $table = 'aprobaciones_autorizacion';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['decision' => DecisionAprobacion::class, 'creado_en' => 'datetime'];
    }
}
