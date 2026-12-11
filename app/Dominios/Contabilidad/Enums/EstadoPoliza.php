<?php

namespace App\Dominios\Contabilidad\Enums;

/**
 * borrador ──contabilizar──> contabilizada (inmutable).
 * Una póliza contabilizada nunca cambia: se corrige con una póliza de reverso
 * (tipo reverso, poliza_reversada_id = original).
 */
enum EstadoPoliza: string
{
    case Borrador = 'borrador';
    case Contabilizada = 'contabilizada';
}
