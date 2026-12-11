<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Servicios;

use App\Dominios\Organizacion\Modelos\HorarioOperacion;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Nucleo\Seguridad\AmbitoOperacion;

/**
 * Construye el AmbitoOperacion de cada unidad organizacional (el Resolutor completa ancestros).
 */
final class AmbitosOrganizacion
{
    public static function de(Region|Zona|Sucursal|NodoOperativo|HorarioOperacion $unidad): AmbitoOperacion
    {
        return match (true) {
            $unidad instanceof Region => new AmbitoOperacion($unidad->empresa_id, regionId: $unidad->id),
            $unidad instanceof Zona => new AmbitoOperacion($unidad->empresa_id, zonaId: $unidad->id),
            $unidad instanceof Sucursal => new AmbitoOperacion($unidad->empresa_id, sucursalId: $unidad->id),
            $unidad instanceof NodoOperativo => new AmbitoOperacion($unidad->empresa_id, nodoId: $unidad->id),
            default => new AmbitoOperacion($unidad->empresa_id, sucursalId: $unidad->sucursal_id, nodoId: $unidad->nodo_operativo_id),
        };
    }

    /**
     * Ámbito "padre" donde se crea una unidad nueva: la región/zona destino o toda la empresa.
     */
    public static function padre(int $empresaId, ?Region $region = null, ?Zona $zona = null, ?Sucursal $sucursal = null): AmbitoOperacion
    {
        return match (true) {
            $sucursal !== null => new AmbitoOperacion($empresaId, sucursalId: $sucursal->id),
            $zona !== null => new AmbitoOperacion($empresaId, zonaId: $zona->id),
            $region !== null => new AmbitoOperacion($empresaId, regionId: $region->id),
            default => AmbitoOperacion::empresa($empresaId),
        };
    }
}
