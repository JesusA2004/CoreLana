<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Bitácora inmutable de reimpresiones de un recibo (PDF o ticket).
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $recibo_id
 * @property int $numero
 * @property string $formato
 * @property int|null $usuario_id
 * @property int|null $dispositivo_id
 * @property string|null $motivo
 * @property string|null $pdf_sha256
 * @property CarbonImmutable $created_at
 */
class ReimpresionRecibo extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'reimpresiones_recibo';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return ['numero' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
