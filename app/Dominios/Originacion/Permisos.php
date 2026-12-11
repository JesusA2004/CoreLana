<?php

namespace App\Dominios\Originacion;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos de Originación. Toda acción expuesta (incluidas consultas, simulación,
 * descargas y métricas) tiene permiso propio. Se verifican con Autorizador y el ámbito de la
 * sucursal/nodo de la solicitud.
 *
 * Rol base mesa_control (analistas administrativos, sin caja): expediente.capturar,
 * solicitud.ver, solicitud.validar_mesa, solicitud.devolver, solicitud.rechazar,
 * solicitud.evaluar, solicitud.dictaminar, solicitud.aprobar (por monto), motivo_rechazo.ver,
 * historial_rechazos.ver, aval.gestionar, garantia.gestionar, visita.registrar.
 */
final class Permisos implements CatalogoPermisos
{
    public const PROSPECTO_VER = 'originacion.prospecto.ver';

    public const PROSPECTO_CREAR = 'originacion.prospecto.crear';

    public const PROSPECTO_EDITAR = 'originacion.prospecto.editar';

    public const PROSPECTO_CONVERTIR = 'originacion.prospecto.convertir';

    public const PROSPECTO_DESCARTAR = 'originacion.prospecto.descartar';

    public const SOLICITUD_VER = 'originacion.solicitud.ver';

    public const SOLICITUD_CREAR = 'originacion.solicitud.crear';

    public const SOLICITUD_EDITAR = 'originacion.solicitud.editar';

    public const SOLICITUD_ENVIAR_A_REVISION = 'originacion.solicitud.enviar_a_revision';

    public const SOLICITUD_VALIDAR_MESA = 'originacion.solicitud.validar_mesa';

    public const SOLICITUD_REGISTRAR_INVESTIGACION = 'originacion.solicitud.registrar_investigacion';

    public const SOLICITUD_EVALUAR = 'originacion.solicitud.evaluar';

    public const SOLICITUD_DICTAMINAR = 'originacion.solicitud.dictaminar';

    public const SOLICITUD_ENVIAR_A_COMITE = 'originacion.solicitud.enviar_a_comite';

    public const SOLICITUD_APROBAR = 'originacion.solicitud.aprobar';

    public const SOLICITUD_RECHAZAR = 'originacion.solicitud.rechazar';

    public const SOLICITUD_DEVOLVER = 'originacion.solicitud.devolver';

    public const MOTIVO_RECHAZO_VER = 'originacion.motivo_rechazo.ver';

    public const MOTIVO_RECHAZO_GESTIONAR = 'originacion.motivo_rechazo.gestionar';

    public const HISTORIAL_RECHAZOS_VER = 'originacion.historial_rechazos.ver';

    public const SOLICITUD_CONTRAPROPONER = 'originacion.solicitud.contraproponer';

    public const SOLICITUD_RESPONDER_CONTRAPROPUESTA = 'originacion.solicitud.responder_contrapropuesta';

    public const SOLICITUD_CANCELAR = 'originacion.solicitud.cancelar';

    public const SOLICITUD_MARCAR_LISTA = 'originacion.solicitud.marcar_lista';

    public const SOLICITUD_EXPIRAR = 'originacion.solicitud.expirar';

    public const SOLICITUD_ETIQUETAR = 'originacion.solicitud.etiquetar';

    public const GARANTIA_GESTIONAR = 'originacion.garantia.gestionar';

    public const AVAL_GESTIONAR = 'originacion.aval.gestionar';

    public const EXPEDIENTE_CAPTURAR = 'originacion.expediente.capturar';

    public const VISITA_PROGRAMAR = 'originacion.visita.programar';

    public const VISITA_REGISTRAR = 'originacion.visita.registrar';

    public const REGLA_EVALUACION_VER = 'originacion.regla_evaluacion.ver';

    public const REGLA_EVALUACION_GESTIONAR = 'originacion.regla_evaluacion.gestionar';

    public const PARAMETROS_EVALUACION_GESTIONAR = 'originacion.parametros_evaluacion.gestionar';

    public const COMITE_VER = 'originacion.comite.ver';

    public const COMITE_GESTIONAR = 'originacion.comite.gestionar';

    public const SESION_COMITE_GESTIONAR = 'originacion.sesion_comite.gestionar';

    public const COMITE_VOTAR = 'originacion.comite.votar';

    public const EXCEPCION_AUTORIZAR = 'originacion.excepcion.autorizar';

    public const CONTRATO_GENERAR = 'originacion.contrato.generar';

    public const CONTRATO_REGISTRAR_FIRMA = 'originacion.contrato.registrar_firma';

    public const CONTRATO_DESCARGAR = 'originacion.contrato.descargar';

    public const PLANTILLA_CONTRATO_VER = 'originacion.plantilla_contrato.ver';

    public const PLANTILLA_CONTRATO_GESTIONAR = 'originacion.plantilla_contrato.gestionar';

    public const SIMULACION_SIMULAR = 'originacion.simulacion.simular';

    public const METRICAS_VER = 'originacion.metricas.ver';

    public static function definiciones(): array
    {
        return [
            self::PROSPECTO_VER => ['descripcion' => 'Consultar prospectos'],
            self::PROSPECTO_CREAR => ['descripcion' => 'Capturar prospectos'],
            self::PROSPECTO_EDITAR => ['descripcion' => 'Editar y reasignar prospectos'],
            self::PROSPECTO_CONVERTIR => ['descripcion' => 'Convertir un prospecto en persona/cliente', 'sensible' => true],
            self::PROSPECTO_DESCARTAR => ['descripcion' => 'Descartar prospectos'],
            self::SOLICITUD_VER => ['descripcion' => 'Consultar y listar solicitudes de crédito, su historial y simulación'],
            self::SOLICITUD_CREAR => ['descripcion' => 'Capturar solicitudes de crédito'],
            self::SOLICITUD_EDITAR => ['descripcion' => 'Editar una solicitud en captura'],
            self::SOLICITUD_ENVIAR_A_REVISION => ['descripcion' => 'Enviar (o reenviar tras devolución) una solicitud a mesa de control'],
            self::SOLICITUD_VALIDAR_MESA => ['descripcion' => 'Mesa de control: validar el expediente y pasar a investigación'],
            self::SOLICITUD_REGISTRAR_INVESTIGACION => ['descripcion' => 'Concluir la investigación de campo y pasar a evaluación'],
            self::SOLICITUD_EVALUAR => ['descripcion' => 'Ejecutar la evaluación crediticia (capacidad de pago y pre-scoring)'],
            self::SOLICITUD_DICTAMINAR => ['descripcion' => 'Emitir el dictamen del analista', 'sensible' => true],
            self::SOLICITUD_ENVIAR_A_COMITE => ['descripcion' => 'Turnar una solicitud a sesión de comité'],
            self::SOLICITUD_APROBAR => ['descripcion' => 'Aprobar solicitudes de crédito según facultades por monto', 'sensible' => true, 'por_monto' => true],
            self::SOLICITUD_RECHAZAR => ['descripcion' => 'Rechazar solicitudes con motivo de catálogo y comentario (mesa de control, análisis, comité)', 'sensible' => true],
            self::SOLICITUD_DEVOLVER => ['descripcion' => 'Devolver una solicitud al promotor con observaciones'],
            self::MOTIVO_RECHAZO_VER => ['descripcion' => 'Consultar el catálogo de motivos de rechazo'],
            self::MOTIVO_RECHAZO_GESTIONAR => ['descripcion' => 'Configurar el catálogo de motivos de rechazo de la empresa'],
            self::HISTORIAL_RECHAZOS_VER => ['descripcion' => 'Consultar el historial de rechazos de una persona'],
            self::SOLICITUD_CONTRAPROPONER => ['descripcion' => 'Emitir contrapropuestas (monto/plazo/frecuencia)', 'sensible' => true, 'por_monto' => true],
            self::SOLICITUD_RESPONDER_CONTRAPROPUESTA => ['descripcion' => 'Registrar la aceptación o rechazo del cliente a una contrapropuesta'],
            self::SOLICITUD_CANCELAR => ['descripcion' => 'Cancelar solicitudes no finalizadas', 'sensible' => true],
            self::SOLICITUD_MARCAR_LISTA => ['descripcion' => 'Marcar una solicitud con contrato firmado como lista para desembolso', 'sensible' => true],
            self::SOLICITUD_EXPIRAR => ['descripcion' => 'Expirar solicitudes sin movimiento (proceso programado)', 'sensible' => true],
            self::SOLICITUD_ETIQUETAR => ['descripcion' => 'Asignar etiquetas y subestatus a solicitudes'],
            self::GARANTIA_GESTIONAR => ['descripcion' => 'Registrar y retirar garantías de una solicitud'],
            self::AVAL_GESTIONAR => ['descripcion' => 'Ligar y desligar avales de una solicitud'],
            self::EXPEDIENTE_CAPTURAR => ['descripcion' => 'Capturar y completar el expediente de la solicitud (estudio socioeconómico)'],
            self::VISITA_PROGRAMAR => ['descripcion' => 'Programar y cancelar visitas de investigación'],
            self::VISITA_REGISTRAR => ['descripcion' => 'Registrar el resultado y la geolocalización de una visita'],
            self::REGLA_EVALUACION_VER => ['descripcion' => 'Consultar reglas y parámetros de evaluación'],
            self::REGLA_EVALUACION_GESTIONAR => ['descripcion' => 'Crear versiones y retirar reglas de pre-scoring', 'sensible' => true],
            self::PARAMETROS_EVALUACION_GESTIONAR => ['descripcion' => 'Configurar parámetros de capacidad de pago', 'sensible' => true],
            self::COMITE_VER => ['descripcion' => 'Consultar comités, miembros y sesiones'],
            self::COMITE_GESTIONAR => ['descripcion' => 'Crear comités y administrar sus miembros', 'sensible' => true],
            self::SESION_COMITE_GESTIONAR => ['descripcion' => 'Abrir y cerrar sesiones de comité'],
            self::COMITE_VOTAR => ['descripcion' => 'Votar solicitudes en sesión de comité', 'sensible' => true],
            self::EXCEPCION_AUTORIZAR => ['descripcion' => 'Autorizar excepciones de política al aprobar', 'sensible' => true, 'por_monto' => true],
            self::CONTRATO_GENERAR => ['descripcion' => 'Generar el contrato (PDF) de una solicitud aprobada'],
            self::CONTRATO_REGISTRAR_FIRMA => ['descripcion' => 'Registrar firmas del contrato', 'sensible' => true],
            self::CONTRATO_DESCARGAR => ['descripcion' => 'Descargar el contrato (URL temporal)'],
            self::PLANTILLA_CONTRATO_VER => ['descripcion' => 'Consultar plantillas de contrato'],
            self::PLANTILLA_CONTRATO_GESTIONAR => ['descripcion' => 'Registrar y desactivar plantillas de contrato', 'sensible' => true],
            self::SIMULACION_SIMULAR => ['descripcion' => 'Simular créditos previo a la captura'],
            self::METRICAS_VER => ['descripcion' => 'Consultar métricas de tiempos de respuesta por estado'],
        ];
    }
}
