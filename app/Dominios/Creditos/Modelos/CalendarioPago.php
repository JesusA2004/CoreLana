<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Encabezado INMUTABLE de un calendario de pagos (versionado por condiciones).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $version_condiciones_id
 * @property int $numero_version
 * @property int $desde_cuota
 * @property string $motivo
 * @property CarbonImmutable|null $created_at
 */
class CalendarioPago extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'calendarios_pago';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['numero_version' => 'integer', 'desde_cuota' => 'integer'];
    }
}
