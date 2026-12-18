<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

enum TipoMovimientoCredito: string
{
    case Desembolso = 'desembolso';
    case Cargo = 'cargo';
    case Moratorio = 'moratorio';
    case Pago = 'pago';
    case Condonacion = 'condonacion';
    case Ajuste = 'ajuste';
    case Recalculo = 'recalculo';
    case TraspasoVencida = 'traspaso_vencida';
    case TraspasoVigente = 'traspaso_vigente';
    case Castigo = 'castigo';
    case Liquidacion = 'liquidacion';
    /** Aplicación de saldo a favor a cuotas exigibles (clase SALDO_FAVOR; no es dinero nuevo). */
    case AplicacionSaldoAFavor = 'aplicacion_saldo';
    case Reverso = 'reverso';
    /** Saldo inicial de un crédito migrado (clase MIGRACION), uno por concepto (docs/creditos.md «Créditos migrados»). */
    case SaldoInicialMigracion = 'saldo_inicial_migracion';

    public function reversable(): bool
    {
        return in_array($this, [self::Pago, self::Condonacion, self::Cargo, self::Ajuste, self::AplicacionSaldoAFavor], true);
    }

    /** @return list<self> */
    public static function reversables(): array
    {
        return array_values(array_filter(self::cases(), fn (self $t) => $t->reversable()));
    }
}
