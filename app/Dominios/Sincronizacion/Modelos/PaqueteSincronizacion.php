<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Manifiesto de una descarga. Inmutable salvo acusado_en (una vez).
 *
 * secciones: {seccion: {version_base, version, cursor_entrada, siguiente_cursor, reinicio, hay_mas, upserts,
 * eliminados, instantanea: bool, huellas: {clave: hash|null}}}
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $dispositivo_id
 * @property int $usuario_id
 * @property array<string, array<string, mixed>> $secciones
 * @property list<string> $cambios_pendientes
 * @property int $total_elementos
 * @property int $tamano_bytes
 * @property string $hash_contenido
 * @property CarbonImmutable $generado_en
 * @property CarbonImmutable|null $acusado_en
 * @property CarbonImmutable|null $created_at
 */
class PaqueteSincronizacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'paquetes_sincronizacion';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'secciones' => 'array',
            'cambios_pendientes' => 'array',
            'generado_en' => 'datetime',
            'acusado_en' => 'datetime',
        ];
    }
}
