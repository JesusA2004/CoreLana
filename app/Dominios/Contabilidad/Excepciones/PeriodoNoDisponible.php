<?php

namespace App\Dominios\Contabilidad\Excepciones;

final class PeriodoNoDisponible extends ErrorContable
{
    protected string $codigo = 'contabilidad.periodo_no_disponible';
}
