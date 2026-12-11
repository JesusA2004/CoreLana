<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Riesgos\Contratos\FuenteCarteraRiesgo;

/**
 * Sin cartera hasta que Créditos publique su implementación (no inventa datos).
 */
final class FuenteCarteraRiesgoNula implements FuenteCarteraRiesgo
{
    public function exposiciones(): iterable
    {
        return [];
    }
}
