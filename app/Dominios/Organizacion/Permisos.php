<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Organización + SaaS.
 */
final class Permisos implements CatalogoPermisos
{
    public static function definiciones(): array
    {
        $p = [];

        foreach (['region' => 'regiones', 'zona' => 'zonas', 'sucursal' => 'sucursales'] as $recurso => $plural) {
            $p["organizacion.{$recurso}.ver"] = ['descripcion' => "Consultar {$plural}"];
            $p["organizacion.{$recurso}.crear"] = ['descripcion' => "Crear {$plural}", 'sensible' => true];
            $p["organizacion.{$recurso}.editar"] = ['descripcion' => "Editar {$plural}", 'sensible' => true];
            $p["organizacion.{$recurso}.desactivar"] = ['descripcion' => "Desactivar o reactivar {$plural}", 'sensible' => true];
            $p["organizacion.{$recurso}.exportar"] = ['descripcion' => "Exportar {$plural}"];
        }

        $p['organizacion.sucursal.asignar_responsable'] = ['descripcion' => 'Asignar responsable de sucursal', 'sensible' => true];

        return $p + [
            'organizacion.tipo_nodo.ver' => ['descripcion' => 'Consultar tipos de nodo operativo'],
            'organizacion.tipo_nodo.crear' => ['descripcion' => 'Crear tipos de nodo operativo'],
            'organizacion.tipo_nodo.editar' => ['descripcion' => 'Editar tipos de nodo operativo'],
            'organizacion.tipo_nodo.desactivar' => ['descripcion' => 'Desactivar tipos de nodo operativo'],

            'organizacion.nodo.ver' => ['descripcion' => 'Consultar nodos operativos'],
            'organizacion.nodo.crear' => ['descripcion' => 'Crear nodos operativos', 'sensible' => true],
            'organizacion.nodo.editar' => ['descripcion' => 'Editar nodos operativos', 'sensible' => true],
            'organizacion.nodo.cambiar_estado' => ['descripcion' => 'Cambiar el estado operativo de un nodo', 'sensible' => true],
            'organizacion.nodo.asignar_responsable' => ['descripcion' => 'Asignar responsable de un nodo', 'sensible' => true],
            'organizacion.nodo.exportar' => ['descripcion' => 'Exportar nodos operativos'],

            'organizacion.geocerca.ver' => ['descripcion' => 'Consultar geocercas'],
            'organizacion.geocerca.crear' => ['descripcion' => 'Crear geocercas'],
            'organizacion.geocerca.editar' => ['descripcion' => 'Editar geocercas'],
            'organizacion.geocerca.desactivar' => ['descripcion' => 'Desactivar geocercas'],
            'organizacion.geocerca.exportar' => ['descripcion' => 'Exportar geocercas'],

            'organizacion.horario.ver' => ['descripcion' => 'Consultar horarios de operación'],
            'organizacion.horario.crear' => ['descripcion' => 'Crear horarios de operación'],
            'organizacion.horario.editar' => ['descripcion' => 'Editar horarios de operación'],
            'organizacion.horario.eliminar' => ['descripcion' => 'Eliminar horarios de operación'],

            'organizacion.dispositivo.ver' => ['descripcion' => 'Consultar dispositivos'],
            'organizacion.dispositivo.autorizar' => ['descripcion' => 'Autorizar o desbloquear dispositivos', 'sensible' => true],
            'organizacion.dispositivo.bloquear' => ['descripcion' => 'Bloquear dispositivos', 'sensible' => true],
            'organizacion.dispositivo.revocar' => ['descripcion' => 'Revocar dispositivos (cierra sus sesiones)', 'sensible' => true],
            'organizacion.dispositivo.asignar' => ['descripcion' => 'Asignar un dispositivo a un usuario', 'sensible' => true],
            'organizacion.dispositivo.exportar' => ['descripcion' => 'Exportar dispositivos'],

            'organizacion.empresa.ver' => ['descripcion' => 'Consultar datos de la empresa'],
            'organizacion.empresa.editar' => ['descripcion' => 'Editar datos de la empresa', 'sensible' => true],
            'organizacion.configuracion.ver' => ['descripcion' => 'Consultar configuraciones de la empresa'],
            'organizacion.configuracion.editar' => ['descripcion' => 'Editar configuraciones de la empresa', 'sensible' => true],

            'organizacion.temporada.ver' => ['descripcion' => 'Consultar la decoración de temporada de la empresa'],
            'organizacion.temporada.configurar' => ['descripcion' => 'Configurar la decoración de temporada (activar, excluir, fijar, vista previa)'],

            'organizacion.suscripcion.ver' => ['descripcion' => 'Consultar la suscripción y el plan'],
            'organizacion.modulo.ver' => ['descripcion' => 'Consultar módulos activos'],
            'organizacion.modulo.activar' => ['descripcion' => 'Activar módulos de la empresa', 'sensible' => true],
            'organizacion.modulo.desactivar' => ['descripcion' => 'Desactivar módulos de la empresa', 'sensible' => true],
        ];
    }
}
