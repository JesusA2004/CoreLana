<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Modelos;

use App\Dominios\Migracion\Enums\EstadoLote;
use App\Dominios\Migracion\Enums\TipoFuente;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lote de migración (un archivo del sistema anterior de un tipo de fuente).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property TipoFuente $tipo_fuente
 * @property string $sistema_origen
 * @property string $nombre_archivo
 * @property string $archivo_sha256
 * @property list<array{rol: string, nombre: string, sha256: string, ruta: string, formato: string}> $archivos
 * @property CarbonImmutable|null $fecha_corte
 * @property EstadoLote $estado
 * @property string|null $etapa_en_curso
 * @property int $progreso_procesadas
 * @property int $progreso_total
 * @property int $filas_total
 * @property int $filas_validas
 * @property int $filas_con_error
 * @property int $filas_con_advertencia
 * @property int $filas_aplicadas
 * @property bool $omitir_errores
 * @property bool $crear_usuarios
 * @property array<string, mixed>|null $resumen
 * @property string|null $poliza_uuid
 * @property string|null $error
 * @property int $iniciado_por
 * @property int|null $autorizado_por
 * @property CarbonImmutable|null $autorizado_en
 * @property CarbonImmutable|null $simulado_en
 * @property CarbonImmutable|null $aplicado_en
 * @property int|null $revertido_por
 * @property CarbonImmutable|null $revertido_en
 * @property string|null $motivo_reversion
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class LoteMigracion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'lotes_migracion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo_fuente' => TipoFuente::class,
            'estado' => EstadoLote::class,
            'archivos' => 'array',
            'resumen' => 'array',
            'fecha_corte' => 'date',
            'omitir_errores' => 'boolean',
            'crear_usuarios' => 'boolean',
            'progreso_procesadas' => 'integer', 'progreso_total' => 'integer',
            'filas_total' => 'integer', 'filas_validas' => 'integer', 'filas_con_error' => 'integer',
            'filas_con_advertencia' => 'integer', 'filas_aplicadas' => 'integer',
            'autorizado_en' => 'datetime', 'simulado_en' => 'datetime', 'aplicado_en' => 'datetime', 'revertido_en' => 'datetime',
        ];
    }

    /** @return HasMany<FilaMigracion, $this> */
    public function filas(): HasMany
    {
        return $this->hasMany(FilaMigracion::class, 'lote_id');
    }
}
