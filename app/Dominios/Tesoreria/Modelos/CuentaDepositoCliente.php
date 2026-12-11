<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Dominios\Tesoreria\Enums\AlcanceCuentaDeposito;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Versión de la configuración "a qué cuenta depositan los clientes" para un ámbito.
 * Histórico: nunca se edita; una versión nueva cierra la anterior (trigger en BD).
 * Vigencia [vigente_desde, vigente_hasta) en timestamptz para que un cambio aplique al instante.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $cuenta_bancaria_id
 * @property AlcanceCuentaDeposito $alcance
 * @property int|null $region_id
 * @property int|null $sucursal_id
 * @property int|null $producto_id
 * @property string $clave_alcance
 * @property CarbonImmutable $vigente_desde
 * @property CarbonImmutable|null $vigente_hasta
 * @property string $beneficiario
 * @property string|null $instrucciones
 * @property string|null $convenio
 * @property int|null $creado_por
 * @property int|null $reemplazada_por_id
 * @property int|null $cerrada_por
 * @property string|null $motivo_cierre
 * @property CarbonImmutable|null $created_at
 * @property-read CuentaBancaria $cuentaBancaria
 */
class CuentaDepositoCliente extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'cuentas_deposito_clientes';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'alcance' => AlcanceCuentaDeposito::class,
            'region_id' => 'integer',
            'sucursal_id' => 'integer',
            'producto_id' => 'integer',
            'vigente_desde' => 'immutable_datetime',
            'vigente_hasta' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<CuentaBancaria, $this> */
    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class);
    }

    public function vigenteEn(CarbonImmutable $instante): bool
    {
        return $this->vigente_desde->lessThanOrEqualTo($instante)
            && ($this->vigente_hasta === null || $this->vigente_hasta->greaterThan($instante));
    }
}
