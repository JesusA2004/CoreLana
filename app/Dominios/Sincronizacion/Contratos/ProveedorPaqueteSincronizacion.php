<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Contratos;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Datos\PaginaCambios;
use App\Models\User;

/**
 * Sección del paquete offline que un dominio aporta (catálogos, cartera, ruta, cobros_hoy, plantillas_ticket,
 * cuenta_deposito…).
 *
 * Registro: cada dominio dueño la etiqueta en su proveedor de servicios:
 *   $this->app->tag([ProveedorPlantillasTicket::class], ProveedorPaqueteSincronizacion::ETIQUETA);
 * Sincronización ya incluye las suyas (RegistroSincronizacion). Los nombres de sección son únicos.
 *
 * Contrato:
 *  - Se ejecuta con la empresa del token en contexto (los modelos con PerteneceAEmpresa ya filtran).
 *  - Devuelve SOLO lo que el usuario/dispositivo necesita para operar (mínimo privilegio, PII enmascarada).
 *  - $cursor es el `siguiente_cursor` que el dispositivo acusó por última vez (null = no tiene datos: envío
 *    completo con reinicio = true). El servidor solo da por entregado un cambio cuando el dispositivo acusa el
 *    manifiesto: un proveedor nunca debe asumir entrega por haber respondido.
 *  - Las eliminaciones (revocaciones) se reportan hasta el acuse.
 *  - Lo más sencillo es extender ProveedorPorInstantanea: se describe el conjunto vigente y el servidor calcula
 *    altas, cambios y bajas contra la línea base acusada del dispositivo.
 */
interface ProveedorPaqueteSincronizacion
{
    public const ETIQUETA = 'sincronizacion.proveedores_paquete';

    /** Nombre único de la sección: [a-z][a-z0-9_]* (p. ej. "cartera"). */
    public function seccion(): string;

    /** Permiso adicional requerido para descargar la sección (null = basta sincronizar_propio). */
    public function permisoRequerido(): ?string;

    public function cambiosDesde(User $usuario, Dispositivo $dispositivo, ?string $cursor, int $limite): PaginaCambios;
}
