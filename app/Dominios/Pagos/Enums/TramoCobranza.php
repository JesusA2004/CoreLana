<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Enums;

use Carbon\CarbonImmutable;

/**
 * Bucket de cobranza de una aplicación (docs/analisis-lendus-reportes.md F.3):
 *  - S (sano): cuota no vencida a la fecha valor (puntual o adelantado) o excedente.
 *  - A (atraso): cuota vencida a la fecha valor, contrato aún no vencido.
 *  - V (vencido): la fecha valor es posterior al vencimiento del contrato.
 */
enum TramoCobranza: string
{
    case Sano = 'S';
    case Atraso = 'A';
    case Vencido = 'V';

    public static function de(CarbonImmutable $fechaValor, ?CarbonImmutable $fechaCuota, ?CarbonImmutable $vencimientoContrato): self
    {
        if ($fechaCuota === null || ! $fechaValor->greaterThan($fechaCuota)) {
            return self::Sano;
        }
        if ($vencimientoContrato !== null && $fechaValor->greaterThan($vencimientoContrato)) {
            return self::Vencido;
        }

        return self::Atraso;
    }
}
