<?php

namespace App\Dominios\Organizacion\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use Database\Factories\EmpresaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Empresa (tenant). No usa PerteneceAEmpresa: es el ancla del aislamiento.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $corporativo_id
 * @property string $clave
 * @property string $razon_social
 * @property string $nombre_comercial
 * @property string|null $rfc
 * @property string $moneda_base
 * @property string $zona_horaria
 * @property string $estado
 */
class Empresa extends Model
{
    /** @use HasFactory<EmpresaFactory> */
    use HasFactory, TieneUuidPublico;

    protected $table = 'empresas';

    protected $guarded = ['id', 'uuid'];

    /**
     * @return BelongsTo<Corporativo, $this>
     */
    public function corporativo(): BelongsTo
    {
        return $this->belongsTo(Corporativo::class);
    }

    protected static function newFactory(): EmpresaFactory
    {
        return EmpresaFactory::new();
    }
}
