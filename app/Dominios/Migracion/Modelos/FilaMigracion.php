<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Modelos;

use App\Dominios\Migracion\Enums\EstadoFila;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Fila de staging. `datos` (fila original, puede traer CURP, RFC, nombres) se guarda cifrada;
 * `normalizado` no lleva PII.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $lote_id
 * @property string $tipo_registro
 * @property int $numero_fila
 * @property string|null $clave
 * @property string|null $clave_persona
 * @property array<string, string|null> $datos
 * @property array<string, mixed> $normalizado
 * @property EstadoFila $estado
 * @property list<array{campo: string, codigo: string, mensaje: string}> $errores
 * @property list<array{campo: string, codigo: string, mensaje: string}> $advertencias
 * @property string|null $entidad_tipo
 * @property int|null $entidad_id
 * @property string|null $entidad_uuid
 * @property CarbonImmutable|null $aplicada_en
 */
class FilaMigracion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'filas_migracion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'datos' => 'encrypted:array',
            'normalizado' => 'array',
            'errores' => 'array',
            'advertencias' => 'array',
            'estado' => EstadoFila::class,
            'numero_fila' => 'integer',
            'aplicada_en' => 'datetime',
        ];
    }
}
