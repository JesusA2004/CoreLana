<?php

namespace App\Dominios\Personas\Enums;

enum TipoRelacion: string
{
    case Aval = 'aval';
    case ObligadoSolidario = 'obligado_solidario';
    case RepresentanteLegal = 'representante_legal';
    case Beneficiario = 'beneficiario';
    case Conyuge = 'conyuge';
    case Familiar = 'familiar';
    case Socio = 'socio';
    case Apoderado = 'apoderado';
    case DependienteEconomico = 'dependiente_economico';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
