<?php

namespace App\Dominios\Contabilidad\Excepciones;

final class PolizaDescuadrada extends ErrorContable
{
    protected string $codigo = 'contabilidad.poliza_descuadrada';
}
