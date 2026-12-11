<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Contabilidad\Datos\DimensionesContables;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Modelos\CentroCosto;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Gastos\Acciones\InstalarReglasContablesGastos as Reglas;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Contabilización SÍNCRONA (dentro de la transacción de Gastos) con MotorContabilizacion:
 *
 *  - gastos.gasto_reconocido:   subtotal → cargo @cuenta_gasto / abono @acreedor;  iva → cargo @iva_acreditable / abono @acreedor
 *  - gastos.gasto_pagado_banco: importe → cargo @acreedor / abono @banco[cuenta_bancaria]
 *  - Efectivo: lo contabiliza Caja (caja.egreso_autorizado: cargo @contrapartida = acreedor / abono caja).
 *
 * Solo se contabiliza la parte de la EMPRESA (monto_empresa); si el empleado absorbe una parte,
 * el IVA se prorratea: iva_empresa = round(iva × monto_empresa / total, 2, HalfUp) y
 * subtotal_empresa = monto_empresa − iva_empresa (así la póliza siempre suma monto_empresa).
 */
final class ContabilizadorGastos
{
    public function __construct(
        private readonly MotorContabilizacion $motor,
        private readonly ConfiguracionGastos $configuracion,
    ) {}

    /**
     * @return array{subtotal: BigDecimal, iva: BigDecimal}
     */
    public static function parteEmpresa(Gasto $gasto): array
    {
        if ($gasto->monto_empleado->isZero()) {
            return ['subtotal' => $gasto->subtotal, 'iva' => $gasto->iva];
        }
        $iva = Decimal::dividir($gasto->iva->multipliedBy($gasto->monto_empresa), $gasto->total)->toScale(2, RoundingMode::HalfUp);

        return ['subtotal' => $gasto->monto_empresa->minus($iva), 'iva' => $iva];
    }

    public function reconocimiento(Gasto $gasto, CarbonImmutable $fecha, int $usuarioId): Poliza
    {
        $parte = self::parteEmpresa($gasto);

        return $this->contabilizar(fn () => $this->motor->contabilizar(new EventoContable(
            empresaId: $gasto->empresa_id,
            tipo: Reglas::EVENTO_RECONOCIDO,
            uuidOrigen: $gasto->uuid,
            fechaContable: $fecha,
            importes: ['subtotal' => (string) $parte['subtotal'], 'iva' => (string) $parte['iva']],
            moneda: $gasto->moneda,
            dimensiones: $this->dimensiones($gasto),
            terceros: ['principal' => new TerceroContable('gasto', $gasto->id, $gasto->uuid)],
            cuentas: [
                'cuenta_gasto' => $this->codigoCuentaGasto($gasto),
                'iva_acreditable' => $this->configuracion->cuentaIvaAcreditable(),
                'acreedor' => $this->configuracion->cuentaAcreedor(),
            ],
            concepto: mb_substr("Gasto {$gasto->folio}: {$gasto->concepto}", 0, 250),
            usuarioId: $usuarioId,
        )));
    }

    public function pagoBanco(Gasto $gasto, CuentaBancaria $cuenta, CarbonImmutable $fecha, int $usuarioId): Poliza
    {
        $banco = $cuenta->cuenta_contable_id !== null
            ? (string) CuentaContable::query()->whereKey($cuenta->cuenta_contable_id)->value('codigo')
            : $this->configuracion->cuentaBancoPorOmision();

        return $this->contabilizar(fn () => $this->motor->contabilizar(new EventoContable(
            empresaId: $gasto->empresa_id,
            tipo: Reglas::EVENTO_PAGO_BANCO,
            uuidOrigen: $gasto->uuid,
            fechaContable: $fecha,
            importes: ['importe' => (string) $gasto->monto_empresa],
            moneda: $gasto->moneda,
            dimensiones: $this->dimensiones($gasto),
            terceros: [
                'principal' => new TerceroContable('gasto', $gasto->id, $gasto->uuid),
                'cuenta_bancaria' => new TerceroContable('cuenta_bancaria', $cuenta->id, $cuenta->uuid),
            ],
            cuentas: ['acreedor' => $this->configuracion->cuentaAcreedor(), 'banco' => $banco],
            concepto: mb_substr("Pago gasto {$gasto->folio} ({$gasto->medio_pago->value})", 0, 250),
            usuarioId: $usuarioId,
        )));
    }

    /** Contra-asiento de la póliza de un evento (idempotente: si ya existe el reverso, lo devuelve). */
    public function reversar(string $evento, string $uuidOrigen, string $motivo, int $usuarioId, ?int $autorizadoPor, CarbonImmutable $fecha): Poliza
    {
        return $this->contabilizar(fn () => $this->motor->reversarPorOrigen($evento, $uuidOrigen, $motivo, $autorizadoPor, $fecha, $usuarioId));
    }

    private function codigoCuentaGasto(Gasto $gasto): string
    {
        if ($gasto->cuenta_contable_id !== null) {
            return (string) CuentaContable::query()->whereKey($gasto->cuenta_contable_id)->value('codigo');
        }

        return $this->configuracion->cuentaGastoPorOmision();
    }

    private function dimensiones(Gasto $gasto): DimensionesContables
    {
        $centro = $gasto->centro_costo_id !== null ? CentroCosto::query()->whereKey($gasto->centro_costo_id)->value('clave') : null;

        return new DimensionesContables(sucursalId: $gasto->sucursal_id, nodoId: $gasto->nodo_operativo_id, centroCosto: is_string($centro) ? $centro : null);
    }

    /**
     * Traduce los errores contables a un error de negocio de Gastos (la transacción revierte igual).
     *
     * @param  Closure(): Poliza  $operacion
     */
    private function contabilizar(Closure $operacion): Poliza
    {
        try {
            return $operacion();
        } catch (ErrorContable $e) {
            throw new ErrorGasto('contabilidad', 'No fue posible contabilizar el gasto: '.$e->getMessage(), ['error' => class_basename($e)]);
        }
    }
}
