<?php

namespace App\Dominios\Contabilidad\Modelos;

use App\Dominios\Contabilidad\Enums\NaturalezaCuenta;
use App\Dominios\Contabilidad\Enums\TipoCuenta;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Database\Factories\Contabilidad\CuentaContableFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Cuenta del catálogo. Solo las cuentas de detalle (acepta_movimientos) reciben
 * partidas (trigger contabilidad_proteger_partida); las acumulativas suman a sus hijas.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $catalogo_id
 * @property string $codigo
 * @property string $nombre
 * @property int $nivel
 * @property int|null $padre_id
 * @property NaturalezaCuenta $naturaleza
 * @property TipoCuenta $tipo
 * @property bool $acepta_movimientos
 * @property bool $requiere_auxiliar
 * @property string|null $moneda
 * @property string|null $codigo_agrupador
 * @property bool $activa
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CuentaContable extends Model
{
    /** @use HasFactory<CuentaContableFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'cuentas_contables';

    protected $guarded = ['id', 'uuid', 'nivel'];

    protected function casts(): array
    {
        return [
            'naturaleza' => NaturalezaCuenta::class,
            'tipo' => TipoCuenta::class,
            'nivel' => 'integer',
            'acepta_movimientos' => 'boolean',
            'requiere_auxiliar' => 'boolean',
            'activa' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<CatalogoContable, $this>
     */
    public function catalogo(): BelongsTo
    {
        return $this->belongsTo(CatalogoContable::class, 'catalogo_id');
    }

    /**
     * @return BelongsTo<CuentaContable, $this>
     */
    public function padre(): BelongsTo
    {
        return $this->belongsTo(self::class, 'padre_id');
    }

    /**
     * @return HasMany<CuentaContable, $this>
     */
    public function hijas(): HasMany
    {
        return $this->hasMany(self::class, 'padre_id');
    }

    protected static function newFactory(): CuentaContableFactory
    {
        return CuentaContableFactory::new();
    }
}
