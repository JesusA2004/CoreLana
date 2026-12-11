<?php

namespace App\Dominios\Productos\Enums;

/**
 * Momento en que se genera un cargo o seguro.
 */
enum MomentoConcepto: string
{
    case AlInicio = 'al_inicio';
    case Periodico = 'periodico';
    case Eventual = 'eventual';
}
