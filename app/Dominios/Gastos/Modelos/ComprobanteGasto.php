<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Modelos;

use App\Dominios\Gastos\Enums\TipoComprobanteGasto;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Comprobante (CFDI XML/PDF, ticket, foto) de un gasto. INMUTABLE. Archivo en
 * empresas/{uuid}/gastos/{gasto}/comprobantes/{sha256}.{ext}.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $gasto_id
 * @property TipoComprobanteGasto $tipo
 * @property string $disco
 * @property string $ruta
 * @property string|null $nombre_original
 * @property string|null $mime
 * @property int $tamano_bytes
 * @property string $hash_sha256
 * @property string|null $uuid_fiscal
 * @property string|null $version_cfdi
 * @property string|null $rfc_emisor_cifrado
 * @property string|null $rfc_emisor_hash
 * @property string|null $rfc_emisor_mascara
 * @property string|null $nombre_emisor
 * @property BigDecimal|null $subtotal_cfdi
 * @property BigDecimal|null $iva_cfdi
 * @property BigDecimal|null $total_cfdi
 * @property string|null $moneda_cfdi
 * @property CarbonImmutable|null $fecha_emision
 * @property int $subido_por
 * @property CarbonImmutable $created_at
 */
class ComprobanteGasto extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'comprobantes_gasto';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['rfc_emisor_cifrado', 'rfc_emisor_hash'];

    public static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los comprobantes de gasto son inmutables.'));
        static::deleting(fn () => throw new LogicException('Los comprobantes de gasto son inmutables.'));
    }

    protected function casts(): array
    {
        return [
            'gasto_id' => 'integer',
            'tipo' => TipoComprobanteGasto::class,
            'tamano_bytes' => 'integer',
            'rfc_emisor_cifrado' => 'encrypted',
            'subtotal_cfdi' => CastDecimal::class.':2',
            'iva_cfdi' => CastDecimal::class.':2',
            'total_cfdi' => CastDecimal::class.':2',
            'fecha_emision' => 'immutable_datetime',
            'subido_por' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
