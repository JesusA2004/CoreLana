<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;

/**
 * Ámbito organizacional (empresa/región/zona/sucursal/nodo) de una operación de originación.
 */
final class AmbitoSolicitud
{
    public static function de(SolicitudCredito $s): AmbitoOperacion
    {
        return self::paraSucursal($s->sucursal_id, $s->nodo_id);
    }

    public static function paraSucursal(?int $sucursalId, ?int $nodoId = null): AmbitoOperacion
    {
        $empresaId = app(ContextoEmpresa::class)->idRequerido();
        if ($sucursalId === null) {
            return AmbitoOperacion::empresa($empresaId);
        }

        /** @var Sucursal|null $sucursal */
        $sucursal = Sucursal::query()->whereKey($sucursalId)->first(['id', 'region_id', 'zona_id']);

        return new AmbitoOperacion($empresaId, $sucursal?->region_id, $sucursal?->zona_id, $sucursalId, $nodoId);
    }
}
