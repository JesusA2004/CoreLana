<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Originacion\Enums\RolFirmante;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Firma inmutable de un contrato. Método electrónica = marcador hasta integrar proveedor.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $contrato_id
 * @property int|null $persona_id
 * @property int|null $usuario_id
 * @property RolFirmante $rol
 * @property string $metodo
 * @property CarbonImmutable $firmado_en
 * @property array<string, mixed>|null $evidencia
 * @property int $registrada_por
 */
class FirmaContrato extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'firmas_contrato';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['rol' => RolFirmante::class, 'firmado_en' => 'datetime', 'evidencia' => 'array'];
    }
}
