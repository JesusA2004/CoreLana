<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Aviso servidor → dispositivo que se reenvía en cada descarga hasta que el dispositivo lo acusa.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $dispositivo_id
 * @property int|null $usuario_id
 * @property string $tipo
 * @property string|null $seccion
 * @property string|null $clave
 * @property array<string, mixed> $datos
 * @property int $prioridad
 * @property string $origen
 * @property CarbonImmutable $registrado_en
 * @property int $envios
 * @property CarbonImmutable|null $ultimo_envio_en
 * @property CarbonImmutable|null $acusado_en
 * @property int|null $paquete_acuse_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CambioPendienteEntrega extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'cambios_pendientes_entrega';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'datos' => 'array',
            'registrado_en' => 'datetime',
            'ultimo_envio_en' => 'datetime',
            'acusado_en' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'uuid' => $this->uuid,
            'tipo' => $this->tipo,
            'seccion' => $this->seccion,
            'clave' => $this->clave,
            'datos' => $this->datos,
            'prioridad' => $this->prioridad,
            'registrado_en' => $this->registrado_en->toIso8601String(),
            'envios' => $this->envios,
        ];
    }
}
