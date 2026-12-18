<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Bitácora inmutable de un caso (trigger corelana_prohibir_modificacion).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $caso_id
 * @property string $evento
 * @property string|null $estado_anterior
 * @property string $estado_nuevo
 * @property int|null $usuario_id
 * @property array<string, mixed>|null $datos
 * @property CarbonImmutable $ocurrido_en
 */
class HistorialCasoRevision extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $table = 'historial_casos_revision';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'caso_id' => 'integer',
            'usuario_id' => 'integer',
            'datos' => 'array',
            'ocurrido_en' => 'immutable_datetime',
        ];
    }
}
