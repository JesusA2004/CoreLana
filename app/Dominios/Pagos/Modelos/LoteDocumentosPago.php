<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Dominios\Pagos\Enums\EstadoLoteDocumentos;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Lote asíncrono de PDFs (p. ej. estados de cuenta de una sucursal → zip) con progreso.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $tipo
 * @property array<string, mixed> $parametros
 * @property EstadoLoteDocumentos $estado
 * @property int $total
 * @property int $procesados
 * @property string|null $disco
 * @property string|null $ruta_zip
 * @property string|null $error
 * @property int $solicitado_por
 * @property CarbonImmutable|null $terminado_en
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class LoteDocumentosPago extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'lotes_documentos_pago';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'parametros' => 'array',
            'estado' => EstadoLoteDocumentos::class,
            'terminado_en' => 'immutable_datetime',
            'total' => 'integer',
            'procesados' => 'integer',
        ];
    }
}
