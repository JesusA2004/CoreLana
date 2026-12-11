<?php

namespace App\Dominios\Personas\Enums;

enum TipoConsentimiento: string
{
    case TratamientoDatos = 'tratamiento_datos';
    case ConsultaBuro = 'consulta_buro';
    case Geolocalizacion = 'geolocalizacion';
    case Comunicaciones = 'comunicaciones';
    case ComunicacionesComerciales = 'comunicaciones_comerciales';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
