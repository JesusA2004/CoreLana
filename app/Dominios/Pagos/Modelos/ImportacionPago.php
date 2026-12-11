<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Dominios\Pagos\Enums\EstadoImportacionPago;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Importación masiva de pagos (nómina/descuentos): vista previa validada → aplicación en lotes.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $nombre_archivo
 * @property string $hash_archivo
 * @property string $formato
 * @property string|null $ruta_archivo
 * @property int $medio_pago_id
 * @property string $operacion
 * @property EstadoImportacionPago $estado
 * @property int $total_filas
 * @property int $filas_validas
 * @property int $filas_invalidas
 * @property int $procesadas
 * @property int $aplicadas
 * @property int $en_revision
 * @property BigDecimal $monto_total
 * @property int $creado_por
 * @property int|null $confirmado_por
 * @property CarbonImmutable|null $confirmado_en
 * @property CarbonImmutable|null $terminado_en
 * @property string|null $error
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ImportacionPago extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'importaciones_pago';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoImportacionPago::class,
            'monto_total' => CastDecimal::class.':2',
            'confirmado_en' => 'immutable_datetime',
            'terminado_en' => 'immutable_datetime',
            'total_filas' => 'integer',
            'filas_validas' => 'integer',
            'filas_invalidas' => 'integer',
            'procesadas' => 'integer',
            'aplicadas' => 'integer',
            'en_revision' => 'integer',
            'medio_pago_id' => 'integer',
        ];
    }

    /** @return HasMany<FilaImportacionPago, $this> */
    public function filas(): HasMany
    {
        return $this->hasMany(FilaImportacionPago::class, 'importacion_id');
    }

    public function progreso(): int
    {
        return $this->filas_validas + $this->filas_invalidas === 0 ? 100 : (int) floor($this->procesadas * 100 / max(1, $this->total_filas));
    }
}
