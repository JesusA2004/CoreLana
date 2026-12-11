<?php

namespace App\Dominios\Personas\Enums;

enum TipoDocumento: string
{
    case IdentificacionOficial = 'identificacion_oficial';
    case ComprobanteDomicilio = 'comprobante_domicilio';
    case Curp = 'curp';
    case RfcConstancia = 'rfc_constancia';
    case ComprobanteIngresos = 'comprobante_ingresos';
    case ActaConstitutiva = 'acta_constitutiva';
    case PoderNotarial = 'poder_notarial';
    case Contrato = 'contrato';
    case Fotografia = 'fotografia';
    case Otro = 'otro';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
