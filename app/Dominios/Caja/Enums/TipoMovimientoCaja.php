<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

/**
 * Tipos de movimiento de caja, su naturaleza y quién los contabiliza (docs/caja.md §7).
 */
enum TipoMovimientoCaja: string
{
    case FondoInicial = 'fondo_inicial';
    case IngresoPago = 'ingreso_pago';
    case DesembolsoEfectivo = 'desembolso_efectivo';
    case IngresoOtro = 'ingreso_otro';
    case EgresoAutorizado = 'egreso_autorizado';
    case TransferenciaSalida = 'transferencia_salida';
    case TransferenciaEntrada = 'transferencia_entrada';
    case RemesaSalida = 'remesa_salida';
    case FondeoEntrada = 'fondeo_entrada';
    case DepositoBancario = 'deposito_bancario';
    case RetiroAutorizado = 'retiro_autorizado';
    case AjusteSobrante = 'ajuste_sobrante';
    case AjusteFaltante = 'ajuste_faltante';
    case EntregaSalida = 'entrega_salida';
    case EntregaEntrada = 'entrega_entrada';
    case Reverso = 'reverso';

    /** Naturaleza fija del tipo (el reverso toma la contraria del original). */
    public function naturaleza(): ?NaturalezaMovimiento
    {
        return match ($this) {
            self::FondoInicial, self::IngresoPago, self::IngresoOtro, self::TransferenciaEntrada,
            self::FondeoEntrada, self::AjusteSobrante, self::EntregaEntrada => NaturalezaMovimiento::Entrada,
            self::DesembolsoEfectivo, self::EgresoAutorizado, self::TransferenciaSalida, self::RemesaSalida,
            self::DepositoBancario, self::RetiroAutorizado, self::AjusteFaltante, self::EntregaSalida => NaturalezaMovimiento::Salida,
            self::Reverso => null,
        };
    }

    /**
     * Tipos que otros dominios (Pagos, Desembolsos, Tesorería) y la API pública pueden registrar
     * con ServicioCaja::registrarMovimiento(). Los demás los genera Caja internamente.
     *
     * @return list<self>
     */
    public static function registrablesExternamente(): array
    {
        return [
            self::IngresoPago, self::DesembolsoEfectivo, self::IngresoOtro, self::EgresoAutorizado,
            self::RemesaSalida, self::FondeoEntrada, self::DepositoBancario, self::RetiroAutorizado,
        ];
    }

    /** Requiere autorización de un supervisor distinto del operador (segregación). */
    public function requiereAutorizacion(): bool
    {
        return in_array($this, [self::EgresoAutorizado, self::RetiroAutorizado], true);
    }

    /** Requiere cuenta contable de contrapartida (los contabiliza Caja). */
    public function requiereContrapartida(): bool
    {
        return in_array($this, [self::IngresoOtro, self::EgresoAutorizado, self::RetiroAutorizado, self::DepositoBancario], true);
    }

    /**
     * Evento contable que publica Caja para este tipo (null = lo contabiliza el dominio de origen
     * o no tiene efecto contable).
     */
    public function eventoContable(): ?string
    {
        return match ($this) {
            self::IngresoOtro => 'caja.ingreso_otro',
            self::EgresoAutorizado, self::RetiroAutorizado => 'caja.egreso_autorizado',
            self::DepositoBancario => 'caja.deposito_bancario',
            default => null,
        };
    }

    /** Tipos que se pueden revertir por la API de Caja (los de origen externo los revierte su dominio). */
    public function reversiblePorCaja(): bool
    {
        return in_array($this, [self::IngresoOtro, self::EgresoAutorizado, self::RetiroAutorizado, self::DepositoBancario], true);
    }
}
