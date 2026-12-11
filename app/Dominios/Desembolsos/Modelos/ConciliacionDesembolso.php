<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Enlace entre un desembolso bancario y la conciliación de Tesorería (solo se desactiva al deshacerla).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $desembolso_id
 * @property int $conciliacion_bancaria_id
 * @property list<array<string, string>> $movimientos
 * @property string $metodo
 * @property bool $activa
 * @property CarbonImmutable $conciliado_en
 * @property CarbonImmutable|null $deshecha_en
 */
class ConciliacionDesembolso extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'conciliaciones_desembolso';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'desembolso_id' => 'integer',
            'conciliacion_bancaria_id' => 'integer',
            'movimientos' => 'array',
            'activa' => 'boolean',
            'conciliado_en' => 'immutable_datetime',
            'deshecha_en' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
