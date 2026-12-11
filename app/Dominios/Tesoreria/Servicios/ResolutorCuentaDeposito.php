<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Tesoreria\Contratos\ContextoCreditoDeposito;
use App\Dominios\Tesoreria\Datos\CuentaDepositoResuelta;
use App\Dominios\Tesoreria\Enums\EstadoCuentaBancaria;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Modelos\CuentaDepositoCliente;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resuelve la cuenta bancaria a la que debe depositar un cliente.
 *
 * - Lee SIEMPRE de la base primaria, sin caché: si tesorería cambia la configuración, la siguiente
 *   consulta (p. ej. la app del cliente) ya ve la nueva cuenta.
 * - Gana la configuración vigente más específica: producto+sucursal > sucursal > producto >
 *   región (de la sucursal) > empresa. Solo cuentas bancarias activas.
 * - paraCredito() agrega la referencia de pago vigente del crédito.
 */
final class ResolutorCuentaDeposito
{
    public function __construct(
        private readonly ContextoCreditoDeposito $creditos,
        private readonly GeneradorReferenciaPago $referencias,
    ) {}

    public function paraCredito(int $creditoId, ?CarbonImmutable $instante = null): ?CuentaDepositoResuelta
    {
        $contexto = $this->creditos->contexto($creditoId)
            ?? throw new ErrorTesoreria('Crédito desconocido para tesorería.', 'tesoreria.credito_desconocido', 404);

        $resuelta = $this->paraContexto($contexto['sucursal_id'], $contexto['producto_id'], $instante);

        return $resuelta?->conReferencia($this->referencias->vigente('credito', $creditoId)?->referencia);
    }

    public function paraContexto(?int $sucursalId, ?int $productoId, ?CarbonImmutable $instante = null): ?CuentaDepositoResuelta
    {
        $instante ??= CarbonImmutable::now();
        $regionId = $sucursalId !== null ? Sucursal::query()->whereKey($sucursalId)->value('region_id') : null;

        $candidatas = CuentaDepositoCliente::query()
            ->with('cuentaBancaria.banco')
            ->where('vigente_desde', '<=', $instante)
            ->where(fn (Builder $q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $instante))
            ->whereHas('cuentaBancaria', fn (Builder $q) => $q->where('estado', EstadoCuentaBancaria::Activa->value))
            ->where(function (Builder $q) use ($sucursalId, $productoId, $regionId) {
                $q->where('alcance', 'empresa');
                if ($regionId !== null) {
                    $q->orWhere(fn (Builder $q) => $q->where('alcance', 'region')->where('region_id', $regionId));
                }
                if ($productoId !== null) {
                    $q->orWhere(fn (Builder $q) => $q->where('alcance', 'producto')->where('producto_id', $productoId));
                }
                if ($sucursalId !== null) {
                    $q->orWhere(fn (Builder $q) => $q->where('alcance', 'sucursal')->where('sucursal_id', $sucursalId));
                }
                if ($sucursalId !== null && $productoId !== null) {
                    $q->orWhere(fn (Builder $q) => $q->where('alcance', 'producto_sucursal')->where('sucursal_id', $sucursalId)->where('producto_id', $productoId));
                }
            })
            ->get();

        /** @var CuentaDepositoCliente|null $elegida */
        $elegida = $candidatas
            ->sortByDesc(fn (CuentaDepositoCliente $c) => [$c->alcance->prioridad(), $c->vigente_desde->getTimestamp(), $c->id])
            ->first();

        return $elegida !== null ? self::resolver($elegida) : null;
    }

    public static function resolver(CuentaDepositoCliente $config): CuentaDepositoResuelta
    {
        $cuenta = $config->cuentaBancaria;

        return new CuentaDepositoResuelta(
            configuracionUuid: $config->uuid,
            alcance: $config->alcance,
            vigenteDesde: $config->vigente_desde,
            vigenteHasta: $config->vigente_hasta,
            cuentaBancariaUuid: $cuenta->uuid,
            bancoNombre: $cuenta->banco->nombre,
            bancoClave: $cuenta->banco->clave_banxico,
            codigoSpei: $cuenta->banco->codigo_spei,
            beneficiario: $config->beneficiario,
            clabe: $cuenta->clabe_cifrada,
            clabeEnmascarada: $cuenta->clabeEnmascarada(),
            numeroCuenta: $cuenta->numero_cuenta_cifrado,
            numeroCuentaEnmascarado: $cuenta->numeroEnmascarado(),
            moneda: $cuenta->moneda,
            convenio: $config->convenio,
            instrucciones: $config->instrucciones,
        );
    }
}
