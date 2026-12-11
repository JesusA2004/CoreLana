<?php

namespace App\Dominios\Contabilidad\Excepciones;

/**
 * El uuid de un evento ya se contabilizó con un contenido distinto.
 */
final class ConflictoEventoContable extends ErrorContable
{
    protected string $codigo = 'contabilidad.conflicto_evento';

    protected int $estadoHttp = 409;
}
