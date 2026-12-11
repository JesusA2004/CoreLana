<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Dominios\Creditos\Enums\RolAsignacionCartera;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Asignación de un crédito a un gestor con vigencia (historial; se cierra, nunca se borra).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $usuario_id
 * @property int|null $ruta_id
 * @property RolAsignacionCartera $rol
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property string $motivo
 * @property int|null $traspaso_id
 * @property int|null $cobertura_id
 * @property int|null $asignado_por
 * @property CarbonImmutable|null $pendiente_traspaso_desde
 * @property string|null $motivo_pendiente
 */
class AsignacionCartera extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'asignaciones_cartera';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'rol' => RolAsignacionCartera::class,
            'vigente_desde' => 'datetime', 'vigente_hasta' => 'datetime', 'pendiente_traspaso_desde' => 'datetime',
        ];
    }
}
