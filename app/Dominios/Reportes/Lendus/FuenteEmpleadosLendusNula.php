<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Lendus;

use App\Dominios\Reportes\Contratos\FuenteEmpleadosLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;

/** Implementación nula (sin filas) hasta que el dominio dueño registre la suya. */
final class FuenteEmpleadosLendusNula implements FuenteEmpleadosLendus
{
    public function filas(ContextoReporte $contexto): iterable
    {
        return [];
    }

    public function contar(ContextoReporte $contexto): int
    {
        return 0;
    }
}
