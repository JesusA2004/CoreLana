<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Caché de PDFs de estado de cuenta / historial por hash de contenido (mismo contenido ⇒ mismo PDF).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $tipo
 * @property int $credito_id
 * @property string $hash_contenido
 * @property string $disco
 * @property string $ruta
 * @property string $pdf_sha256
 * @property int|null $generado_por
 * @property CarbonImmutable $created_at
 */
class DocumentoPago extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'documentos_pago';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'credito_id' => 'integer'];
    }
}
