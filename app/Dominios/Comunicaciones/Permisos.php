<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Comunicaciones.
 *
 * Los permisos sobre lo propio (bandeja, preferencias, tokens push) terminan en `_propio`
 * para que la app cliente y las apps operativas los reciban por patrón.
 */
final class Permisos implements CatalogoPermisos
{
    public static function definiciones(): array
    {
        return [
            'comunicaciones.dispositivo_push.registrar_propio' => ['descripcion' => 'Registrar o rotar el token push del propio dispositivo'],
            'comunicaciones.dispositivo_push.eliminar_propio' => ['descripcion' => 'Dar de baja el token push del propio dispositivo'],
            'comunicaciones.notificacion.ver_propio' => ['descripcion' => 'Consultar la propia bandeja de notificaciones'],
            'comunicaciones.notificacion.marcar_leida_propio' => ['descripcion' => 'Marcar como leídas las propias notificaciones'],
            'comunicaciones.preferencia.ver_propio' => ['descripcion' => 'Consultar las propias preferencias de notificación'],
            'comunicaciones.preferencia.editar_propio' => ['descripcion' => 'Editar las propias preferencias y horario de silencio'],

            'comunicaciones.plantilla.ver' => ['descripcion' => 'Consultar plantillas de mensajes'],
            'comunicaciones.plantilla.crear' => ['descripcion' => 'Crear plantillas de mensajes', 'sensible' => true],
            'comunicaciones.plantilla.editar' => ['descripcion' => 'Editar plantillas (crea nueva versión)', 'sensible' => true],
            'comunicaciones.plantilla.desactivar' => ['descripcion' => 'Desactivar plantillas', 'sensible' => true],
            'comunicaciones.plantilla.previsualizar' => ['descripcion' => 'Previsualizar plantillas con datos de ejemplo'],

            'comunicaciones.programacion.ver' => ['descripcion' => 'Consultar programaciones de recordatorio'],
            'comunicaciones.programacion.crear' => ['descripcion' => 'Crear programaciones de recordatorio', 'sensible' => true],
            'comunicaciones.programacion.editar' => ['descripcion' => 'Editar programaciones de recordatorio', 'sensible' => true],
            'comunicaciones.programacion.pausar' => ['descripcion' => 'Pausar programaciones de recordatorio'],
            'comunicaciones.programacion.reanudar' => ['descripcion' => 'Reanudar programaciones de recordatorio', 'sensible' => true],
            'comunicaciones.programacion.probar' => ['descripcion' => 'Enviar una prueba de la programación al propio usuario'],
            'comunicaciones.ejecucion.ver' => ['descripcion' => 'Consultar la bitácora de ejecuciones de recordatorios'],

            'comunicaciones.envio.ver' => ['descripcion' => 'Consultar envíos de notificación (administración)'],

            'comunicaciones.configuracion.ver' => ['descripcion' => 'Consultar la configuración de comunicaciones'],
            'comunicaciones.configuracion.editar' => ['descripcion' => 'Editar remitente, horario de silencio y límites de envío', 'sensible' => true],
            'comunicaciones.integracion.configurar' => ['descripcion' => 'Configurar la cuenta de servicio de Firebase (FCM)', 'sensible' => true],
        ];
    }
}
