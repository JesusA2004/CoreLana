<?php

declare(strict_types=1);

namespace App\Dominios\Rutas;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Rutas (rutas, jornadas, rastreo, alertas, visitas).
 *
 * Privacidad: "propia" = solo datos del propio usuario; los permisos de equipo se evalúan con el
 * ámbito de la ruta/jornada (sucursal → nodo) y los listados se filtran por el alcance del usuario.
 */
final class Permisos implements CatalogoPermisos
{
    public const RUTA_VER = 'rutas.ruta.ver';

    public const RUTA_CREAR = 'rutas.ruta.crear';

    public const RUTA_EDITAR = 'rutas.ruta.editar';

    public const RUTA_DESACTIVAR = 'rutas.ruta.desactivar';

    public const RUTA_ASIGNAR = 'rutas.ruta.asignar';

    public const RUTA_VER_PROPIA = 'rutas.ruta.ver_propia';

    public const RUTA_EXPORTAR = 'rutas.ruta.exportar';

    public const RUTA_VER_COBERTURA = 'rutas.ruta.ver_cobertura';

    public const COBERTURA_CREAR = 'rutas.cobertura.crear';

    public const COBERTURA_AUTORIZAR = 'rutas.cobertura.autorizar';

    public const COBERTURA_AUTORIZAR_ENTRE_SUCURSALES = 'rutas.cobertura.autorizar_entre_sucursales';

    public const COBERTURA_FINALIZAR = 'rutas.cobertura.finalizar';

    public const COBERTURA_VER = 'rutas.cobertura.ver';

    public const ROTACION_CREAR = 'rutas.rotacion.crear';

    public const ROTACION_VALIDAR = 'rutas.rotacion.validar';

    public const ROTACION_AUTORIZAR = 'rutas.rotacion.autorizar';

    public const ROTACION_EJECUTAR = 'rutas.rotacion.ejecutar';

    public const ROTACION_VER = 'rutas.rotacion.ver';

    public const JORNADA_INICIAR = 'rutas.jornada.iniciar';

    public const JORNADA_CERRAR = 'rutas.jornada.cerrar';

    public const JORNADA_VER_PROPIA = 'rutas.jornada.ver_propia';

    public const JORNADA_VER = 'rutas.jornada.ver';

    public const JORNADA_CERRAR_EQUIPO = 'rutas.jornada.cerrar_equipo';

    public const JORNADA_EXPORTAR = 'rutas.jornada.exportar';

    public const RASTREO_REGISTRAR = 'rutas.rastreo.registrar';

    public const UBICACION_VER_EQUIPO = 'rutas.ubicacion.ver_equipo';

    /** Publicar una versión nueva del aviso de privacidad del rastreo. */
    public const AVISO_RASTREO_PUBLICAR = 'rutas.aviso_rastreo.publicar';

    public const RECORRIDO_VER = 'rutas.recorrido.ver';

    public const RECORRIDO_EXPORTAR = 'rutas.recorrido.exportar';

    public const ALERTA_VER = 'rutas.alerta.ver';

    public const ALERTA_GESTIONAR = 'rutas.alerta.gestionar';

    public const ALERTA_EXPORTAR = 'rutas.alerta.exportar';

    public const VISITA_REGISTRAR = 'rutas.visita.registrar';

    public const VISITA_PLANEAR = 'rutas.visita.planear';

    public const VISITA_VER = 'rutas.visita.ver';

    public const VISITA_EXPORTAR = 'rutas.visita.exportar';

    public const EVIDENCIA_SUBIR = 'rutas.evidencia.subir';

    public const EVIDENCIA_VER = 'rutas.evidencia.ver';

    public static function definiciones(): array
    {
        return [
            self::RUTA_VER => ['descripcion' => 'Consultar rutas de campo de su ámbito'],
            self::RUTA_CREAR => ['descripcion' => 'Crear rutas de campo', 'sensible' => true],
            self::RUTA_EDITAR => ['descripcion' => 'Editar rutas, área permitida y paradas planeadas', 'sensible' => true],
            self::RUTA_DESACTIVAR => ['descripcion' => 'Suspender o desactivar rutas', 'sensible' => true],
            self::RUTA_ASIGNAR => ['descripcion' => 'Asignar gestor titular o suplente a una ruta', 'sensible' => true],
            self::RUTA_VER_PROPIA => ['descripcion' => 'Consultar (y descargar para operar offline) las rutas propias'],
            self::RUTA_EXPORTAR => ['descripcion' => 'Exportar rutas'],
            self::RUTA_VER_COBERTURA => ['descripcion' => 'Consultar el grado de cobertura de rutas (jornadas, visitas, alertas)'],
            self::COBERTURA_CREAR => ['descripcion' => 'Solicitar la cobertura de una ruta por un gestor volante'],
            self::COBERTURA_AUTORIZAR => ['descripcion' => 'Autorizar coberturas de gestor volante (no las propias)', 'sensible' => true],
            self::COBERTURA_AUTORIZAR_ENTRE_SUCURSALES => ['descripcion' => 'Autorizar que un volante cubra una ruta de otra sucursal (gerente regional o superior)', 'sensible' => true],
            self::COBERTURA_FINALIZAR => ['descripcion' => 'Finalizar o cancelar coberturas de gestor volante'],
            self::COBERTURA_VER => ['descripcion' => 'Consultar coberturas de gestor volante de su ámbito'],
            self::ROTACION_CREAR => ['descripcion' => 'Crear y editar planes de rotación de gestores entre rutas'],
            self::ROTACION_VALIDAR => ['descripcion' => 'Validar planes de rotación (cadenas, ciclos, bloqueos)'],
            self::ROTACION_AUTORIZAR => ['descripcion' => 'Autorizar planes de rotación (no los propios)', 'sensible' => true],
            self::ROTACION_EJECUTAR => ['descripcion' => 'Ejecutar planes de rotación autorizados', 'sensible' => true],
            self::ROTACION_VER => ['descripcion' => 'Consultar planes de rotación y su progreso'],

            self::JORNADA_INICIAR => ['descripcion' => 'Iniciar la jornada de campo propia (activa el rastreo con aviso)'],
            self::JORNADA_CERRAR => ['descripcion' => 'Cerrar la jornada de campo propia'],
            self::JORNADA_VER_PROPIA => ['descripcion' => 'Consultar las jornadas, recorridos y alertas propios'],
            self::JORNADA_VER => ['descripcion' => 'Consultar jornadas del equipo en su ámbito'],
            self::JORNADA_CERRAR_EQUIPO => ['descripcion' => 'Cerrar jornadas de otros gestores de su ámbito', 'sensible' => true],
            self::JORNADA_EXPORTAR => ['descripcion' => 'Exportar jornadas'],

            self::RASTREO_REGISTRAR => ['descripcion' => 'Enviar puntos de rastreo de la jornada propia abierta'],
            self::UBICACION_VER_EQUIPO => ['descripcion' => 'Ver la última ubicación de las jornadas abiertas de su ámbito', 'sensible' => true],
            self::AVISO_RASTREO_PUBLICAR => ['descripcion' => 'Publicar una versión nueva del aviso de privacidad del rastreo en jornada', 'sensible' => true],
            self::RECORRIDO_VER => ['descripcion' => 'Ver el recorrido de jornadas de su ámbito', 'sensible' => true],
            self::RECORRIDO_EXPORTAR => ['descripcion' => 'Exportar recorridos', 'sensible' => true],

            self::ALERTA_VER => ['descripcion' => 'Consultar alertas de geocerca e inconsistencias de su ámbito'],
            self::ALERTA_GESTIONAR => ['descripcion' => 'Atender o descartar alertas de su ámbito'],
            self::ALERTA_EXPORTAR => ['descripcion' => 'Exportar alertas'],

            self::VISITA_REGISTRAR => ['descripcion' => 'Registrar visitas de campo propias (incluso offline)'],
            self::VISITA_PLANEAR => ['descripcion' => 'Planear visitas para gestores de su ámbito'],
            self::VISITA_VER => ['descripcion' => 'Consultar visitas de su ámbito'],
            self::VISITA_EXPORTAR => ['descripcion' => 'Exportar visitas'],

            self::EVIDENCIA_SUBIR => ['descripcion' => 'Subir evidencias (fotos, firmas) de visitas propias'],
            self::EVIDENCIA_VER => ['descripcion' => 'Ver evidencias de visitas de su ámbito', 'sensible' => true],
        ];
    }
}
