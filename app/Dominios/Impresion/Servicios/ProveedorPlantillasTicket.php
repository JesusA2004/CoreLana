<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Proveedores\ProveedorPorInstantanea;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Sección "plantillas_ticket" del paquete offline (contrato de Sincronización móvil).
 *
 * Conjunto vigente por dispositivo:
 *   "plantilla:{tipo_comprobante}" → versión vigente para la sucursal del usuario (diseño v1 completo)
 *   "recurso:{uuid}"               → raster PBM (base64) de cada logo/fondo citado
 * Sincronización calcula altas/cambios/bajas contra lo acusado por el dispositivo.
 *
 * Registro (AppServiceProvider, dueño: integración):
 *   $this->app->tag([ProveedorPlantillasTicket::class], ProveedorPaqueteSincronizacion::ETIQUETA);
 */
final class ProveedorPlantillasTicket extends ProveedorPorInstantanea
{
    public function __construct(private readonly ProveedorPaqueteImpresion $paquete) {}

    public function seccion(): string
    {
        return 'plantillas_ticket';
    }

    protected function instantanea(User $usuario, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        $paquete = $this->paquete->construir($usuario->id, null, $instante);

        foreach ($paquete['plantillas'] as $plantilla) {
            yield 'plantilla:'.$plantilla['tipo_comprobante'] => $plantilla;
        }
        foreach ((array) $paquete['recursos'] as $uuid => $recurso) {
            yield 'recurso:'.$uuid => ['uuid' => (string) $uuid, ...$recurso];
        }
    }
}
