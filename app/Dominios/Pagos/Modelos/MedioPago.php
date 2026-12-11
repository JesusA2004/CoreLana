<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Dominios\Pagos\Enums\TipoMedioPago;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Catálogo de medios de pago por empresa.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $codigo
 * @property string $nombre
 * @property TipoMedioPago $tipo
 * @property bool $requiere_caja
 * @property bool $requiere_referencia
 * @property int|null $cuenta_bancaria_id
 * @property string|null $cuenta_contable
 * @property bool $activo
 * @property int|null $creado_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class MedioPago extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'medios_pago';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoMedioPago::class,
            'requiere_caja' => 'boolean',
            'requiere_referencia' => 'boolean',
            'activo' => 'boolean',
            'cuenta_bancaria_id' => 'integer',
        ];
    }
}
