<?php

namespace App\Dominios\Contabilidad\Excepciones;

/**
 * No existe regla de contabilización (o línea para un concepto) para un evento.
 * Nunca se omite silenciosamente un evento financiero.
 */
final class ReglaContableNoEncontrada extends ErrorContable
{
    protected string $codigo = 'contabilidad.regla_no_encontrada';
}
