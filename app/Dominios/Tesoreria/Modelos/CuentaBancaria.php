<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Tesoreria\Enums\EstadoCuentaBancaria;
use App\Dominios\Tesoreria\Enums\TipoCuentaBancaria;
use App\Dominios\Tesoreria\Servicios\Enmascarado;
use App\Dominios\Tesoreria\Servicios\HasherTesoreria;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cuenta bancaria de la empresa. Número y CLABE cifrados (cast encrypted) + hash HMAC por
 * empresa (unicidad/búsqueda) + últimos 4 (enmascarado sin descifrar).
 * El saldo NO se almacena: ver ServicioPosicionEfectivo.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $banco_id
 * @property string $alias
 * @property string $titular
 * @property string $numero_cuenta_cifrado
 * @property string $numero_cuenta_hash
 * @property string $numero_cuenta_ultimos4
 * @property string|null $clabe_cifrada
 * @property string|null $clabe_hash
 * @property string|null $clabe_ultimos4
 * @property string $moneda
 * @property TipoCuentaBancaria $tipo
 * @property int|null $sucursal_id
 * @property int|null $cuenta_contable_id
 * @property BigDecimal $saldo_apertura
 * @property CarbonImmutable|null $fecha_apertura
 * @property array<string, string>|null $credenciales_integracion_cifradas
 * @property EstadoCuentaBancaria $estado
 * @property int|null $creado_por
 * @property-read Banco $banco
 * @property-read CuentaContable|null $cuentaContable
 * @property-read Sucursal|null $sucursal
 */
class CuentaBancaria extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'cuentas_bancarias';

    protected $guarded = ['id', 'uuid', 'empresa_id', 'numero_cuenta_hash', 'numero_cuenta_ultimos4', 'clabe_hash', 'clabe_ultimos4'];

    protected $attributes = ['moneda' => 'MXN', 'estado' => 'activa', 'saldo_apertura' => '0.00'];

    protected $hidden = ['numero_cuenta_cifrado', 'numero_cuenta_hash', 'clabe_cifrada', 'clabe_hash', 'credenciales_integracion_cifradas'];

    protected function casts(): array
    {
        return [
            'numero_cuenta_cifrado' => 'encrypted',
            'clabe_cifrada' => 'encrypted',
            'credenciales_integracion_cifradas' => 'encrypted:array',
            'tipo' => TipoCuentaBancaria::class,
            'estado' => EstadoCuentaBancaria::class,
            'saldo_apertura' => CastDecimal::class.':2',
            'fecha_apertura' => 'immutable_date',
            'sucursal_id' => 'integer',
            'cuenta_contable_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (CuentaBancaria $cuenta): void {
            $empresaId = $cuenta->empresa_id ?? app(ContextoEmpresa::class)->idRequerido();
            $hasher = app(HasherTesoreria::class);

            if ($cuenta->isDirty('numero_cuenta_cifrado')) {
                $numero = HasherTesoreria::normalizar($cuenta->numero_cuenta_cifrado);
                $cuenta->numero_cuenta_hash = $hasher->hash('numero_cuenta', $numero, $empresaId);
                $cuenta->numero_cuenta_ultimos4 = substr($numero, -4);
            }

            if ($cuenta->isDirty('clabe_cifrada')) {
                $clabe = $cuenta->clabe_cifrada;
                $cuenta->clabe_hash = $clabe !== null ? $hasher->hash('clabe', $clabe, $empresaId) : null;
                $cuenta->clabe_ultimos4 = $clabe !== null ? substr($clabe, -4) : null;
            }
        });
    }

    /** @return BelongsTo<Banco, $this> */
    public function banco(): BelongsTo
    {
        return $this->belongsTo(Banco::class);
    }

    /** @return BelongsTo<CuentaContable, $this> */
    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class);
    }

    /** @return BelongsTo<Sucursal, $this> */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function estaActiva(): bool
    {
        return $this->estado === EstadoCuentaBancaria::Activa;
    }

    public function clabeEnmascarada(): ?string
    {
        return Enmascarado::ultimos4($this->clabe_ultimos4, 18);
    }

    public function numeroEnmascarado(): string
    {
        return (string) Enmascarado::ultimos4($this->numero_cuenta_ultimos4, max(strlen($this->numero_cuenta_ultimos4), 10));
    }
}
