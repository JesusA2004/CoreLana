<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Modelos;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Estado de sincronización de un dispositivo.
 *
 * versiones_acusadas: {seccion: {version: int, cursor: string|null, acusado_en: string}}.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $dispositivo_id
 * @property int|null $usuario_id
 * @property int $numero_corto
 * @property string|null $plataforma
 * @property string|null $version_app
 * @property string|null $version_protocolo
 * @property int|null $desfase_reloj_segundos
 * @property CarbonImmutable|null $reloj_dispositivo_en
 * @property CarbonImmutable|null $ultimo_contacto_en
 * @property CarbonImmutable|null $ultimo_inicio_en
 * @property CarbonImmutable|null $ultimo_paquete_en
 * @property CarbonImmutable|null $ultimo_acuse_en
 * @property CarbonImmutable|null $ultima_subida_en
 * @property array<string, array{version: int, cursor: string|null, acusado_en: string|null}> $versiones_acusadas
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Dispositivo $dispositivo
 */
class DispositivoSincronizacion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'dispositivos_sincronizacion';

    protected $guarded = ['id', 'empresa_id'];

    protected $attributes = ['versiones_acusadas' => '{}'];

    protected function casts(): array
    {
        return [
            'versiones_acusadas' => 'array',
            'reloj_dispositivo_en' => 'datetime',
            'ultimo_contacto_en' => 'datetime',
            'ultimo_inicio_en' => 'datetime',
            'ultimo_paquete_en' => 'datetime',
            'ultimo_acuse_en' => 'datetime',
            'ultima_subida_en' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Dispositivo, $this>
     */
    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    public function versionSeccion(string $seccion): int
    {
        return (int) ($this->versiones_acusadas[$seccion]['version'] ?? 0);
    }

    public function cursorSeccion(string $seccion): ?string
    {
        $cursor = $this->versiones_acusadas[$seccion]['cursor'] ?? null;

        return is_string($cursor) ? $cursor : null;
    }
}
