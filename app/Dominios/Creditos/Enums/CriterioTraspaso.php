<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

enum CriterioTraspaso: string
{
    case Seleccion = 'seleccion';
    case Todos = 'todos';
    case Filtro = 'filtro';
}
