<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Contratos\FuenteCarteraDispositivo;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Sin cartera hasta que Créditos registre su implementación (no simula datos).
 */
final class FuenteCarteraDispositivoNula implements FuenteCarteraDispositivo
{
    public function cartera(User $gestor, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        return [];
    }

    public function cobrosDelDia(User $gestor, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        return [];
    }
}
