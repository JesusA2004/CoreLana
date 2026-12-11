<?php

namespace App\Dominios\Originacion\Enums;

enum EstadoProspecto: string
{
    case Nuevo = 'nuevo';
    case Contactado = 'contactado';
    case Calificado = 'calificado';
    case Convertido = 'convertido';
    case Descartado = 'descartado';

    public function esFinal(): bool
    {
        return $this === self::Convertido || $this === self::Descartado;
    }
}
