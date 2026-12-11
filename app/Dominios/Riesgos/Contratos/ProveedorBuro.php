<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Contratos;

use App\Dominios\Riesgos\Datos\RespuestaBuro;
use App\Dominios\Riesgos\Datos\SolicitudConsultaBuro;

/**
 * Adaptador hacia un proveedor de buró (Buró de Crédito, Círculo de Crédito, simulador).
 * Las instancias se obtienen ya configuradas con FabricaProveedoresBuro::para($configuracion).
 *
 * Contrato: nunca lanza por fallas del proveedor (timeout, 5xx, respuesta inválida): devuelve
 * RespuestaBuro::fallida(...) para que la consulta quede registrada como fallida. Nunca escribe
 * en logs la solicitud ni la respuesta.
 */
interface ProveedorBuro
{
    public function consultar(SolicitudConsultaBuro $solicitud): RespuestaBuro;
}
