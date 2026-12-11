<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos de Sincronización móvil.
 *
 * Gestor: sincronizar su dispositivo, operar offline (subir operaciones y consultar su estado), reservar y
 * reportar folios de tickets, registrar impresiones. Supervisor: ver y resolver operaciones en revisión de su
 * ámbito, estadísticas. Administrador: configurar el protocolo.
 */
final class Permisos implements CatalogoPermisos
{
    public const SINCRONIZAR_PROPIO = 'sincronizacion.dispositivo.sincronizar';

    public const OPERAR_OFFLINE = 'sincronizacion.operacion.enviar';

    public const OPERACION_VER_PROPIA = 'sincronizacion.operacion.ver_propia';

    public const FOLIO_RESERVAR = 'sincronizacion.folio.reservar';

    public const FOLIO_REPORTAR = 'sincronizacion.folio.reportar';

    public const IMPRESION_REGISTRAR = 'sincronizacion.impresion.registrar';

    public const REVISION_VER = 'sincronizacion.revision.ver';

    public const REVISION_RESOLVER = 'sincronizacion.revision.resolver';

    public const ESTADISTICA_VER = 'sincronizacion.estadistica.ver';

    public const CONFIGURACION_VER = 'sincronizacion.configuracion.ver';

    public const CONFIGURACION_EDITAR = 'sincronizacion.configuracion.editar';

    public static function definiciones(): array
    {
        return [
            self::SINCRONIZAR_PROPIO => ['descripcion' => 'Sincronizar el dispositivo propio (inicio, descarga del paquete offline y acuses)'],
            self::OPERAR_OFFLINE => ['descripcion' => 'Enviar operaciones capturadas offline desde el dispositivo propio'],
            self::OPERACION_VER_PROPIA => ['descripcion' => 'Consultar el estado de las operaciones offline propias'],
            self::FOLIO_RESERVAR => ['descripcion' => 'Reservar bloques de folios de tickets para el dispositivo propio'],
            self::FOLIO_REPORTAR => ['descripcion' => 'Reportar folios usados y cerrar bloques del dispositivo propio'],
            self::IMPRESION_REGISTRAR => ['descripcion' => 'Registrar la bitácora de impresiones y reimpresiones del dispositivo propio'],
            self::REVISION_VER => ['descripcion' => 'Consultar operaciones offline en revisión de su ámbito', 'sensible' => true],
            self::REVISION_RESOLVER => ['descripcion' => 'Resolver o reprocesar operaciones offline en revisión (no las propias)', 'sensible' => true],
            self::ESTADISTICA_VER => ['descripcion' => 'Consultar estadísticas de sincronización por gestor y día'],
            self::CONFIGURACION_VER => ['descripcion' => 'Consultar la configuración del protocolo de sincronización'],
            self::CONFIGURACION_EDITAR => ['descripcion' => 'Configurar el protocolo de sincronización (lotes, retención, versión mínima)', 'sensible' => true],
        ];
    }
}
