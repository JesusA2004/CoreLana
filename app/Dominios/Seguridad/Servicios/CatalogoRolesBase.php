<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

/**
 * Roles base que se crean en cada empresa (CLAUDE.md) con su conjunto de permisos por
 * PATRONES (fnmatch sobre el nombre del permiso), para que los permisos que agreguen otros
 * dominios después se incorporen al volver a sincronizar (`--roles-base`), sin quitar nada
 * que la empresa haya personalizado.
 *
 * Convención para la app cliente: permisos de la app cliente terminan en `_propio`
 * (p. ej. creditos.estado_cuenta.ver_propio) o viven en el dominio `cliente`.
 *
 * El superadministrador NO es un rol: es la bandera users.es_superadministrador.
 */
final class CatalogoRolesBase
{
    /** Administración de seguridad reservada al administrador de la empresa. */
    private const ADMINISTRACION_SEGURIDAD = [
        'seguridad.usuario.crear', 'seguridad.usuario.editar', 'seguridad.rol.*', 'seguridad.asignacion.crear',
        'seguridad.asignacion.revocar', 'seguridad.limite.crear', 'seguridad.limite.editar', 'seguridad.limite.eliminar',
        'seguridad.sesion.cerrar_todas', 'seguridad.sesion.eliminar_todas', 'seguridad.usuario.dar_de_baja', 'seguridad.usuario.reactivar',
        'seguridad.usuario.bloquear', 'seguridad.usuario.desbloquear', 'seguridad.asignacion.editar', 'organizacion.configuracion.editar', 'organizacion.modulo.activar',
        'organizacion.modulo.desactivar', 'organizacion.empresa.editar',
    ];

    /** Rutas en campo del propio gestor (fijo o volante): su jornada, rastreo, visitas y rutas. */
    public const RUTAS_GESTOR = [
        'rutas.jornada.iniciar', 'rutas.jornada.cerrar', 'rutas.jornada.ver_propia', 'rutas.rastreo.registrar',
        'rutas.visita.registrar', 'rutas.evidencia.subir', 'rutas.ruta.ver_propia', 'rutas.ruta.ver_cobertura',
        'comunicaciones.dispositivo_push.registrar_propio', 'comunicaciones.dispositivo_push.eliminar_propio',
    ];

    /** Supervisión de equipo en Rutas (supervisor y gerente de sucursal). */
    public const RUTAS_SUPERVISION = [
        'rutas.ubicacion.ver_equipo', 'rutas.recorrido.ver', 'rutas.alerta.ver', 'rutas.alerta.gestionar',
        'rutas.cobertura.ver', 'rutas.cobertura.crear', 'rutas.cobertura.finalizar', 'rutas.ruta.ver', 'rutas.aviso_rastreo.publicar',
    ];

    /** Permisos `_propio` de Comunicaciones que reciben TODOS los roles base. */
    public const AUTOSERVICIO_COMUNICACIONES = 'comunicaciones.*.*_propio';

    /** Autoservicio del módulo de sesiones (ver/cerrar/eliminar MIS sesiones) para TODOS los roles base. */
    public const AUTOSERVICIO_SESIONES = 'seguridad.sesion.*_propias';

    /** Gastos — quien solicita (ejecutivo): captura, envía a autorización y comprueba; ve los suyos (filtro en Gastos). */
    public const GASTOS_SOLICITANTE = [
        'gastos.gasto.ver', 'gastos.gasto.crear', 'gastos.gasto.editar', 'gastos.gasto.solicitar', 'gastos.gasto.comprobar',
        'gastos.comprobante.ver', 'gastos.comprobante.subir', 'gastos.categoria.ver', 'gastos.proveedor.ver',
    ];

    /** Gastos — autorización (gerencias; límites por monto en limites_autorizacion). */
    public const GASTOS_AUTORIZADOR = ['gastos.gasto.ver', 'gastos.gasto.autorizar', 'gastos.gasto.rechazar', 'gastos.comprobante.ver', 'gastos.reporte.ver'];

    /** Gastos — pago desde caja propia (cajero, coordinadora de caja). */
    public const GASTOS_PAGADOR = ['gastos.gasto.ver', 'gastos.gasto.pagar', 'gastos.comprobante.ver'];

    /** Gastos — consulta, reportes y exportación (contador; el auditor ya los tiene por *.ver/*.exportar). */
    public const GASTOS_CONSULTA = ['gastos.*.ver', 'gastos.gasto.exportar', 'gastos.reporte.*'];

    /** Créditos — consulta de campo/comercial (ver créditos, cartera, estado de cuenta) + cotizar liquidación. */
    /** Bandeja de revisiones (mesa de control/supervisión): ver, tomar, asignar y resolver casos de su ámbito. */
    public const REVISIONES_SUPERVISION = ['revisiones.bandeja.ver_propia', 'revisiones.bandeja.ver_sucursal', 'revisiones.caso.tomar',
        'revisiones.caso.asignar', 'revisiones.caso.resolver', 'revisiones.caso.descartar', 'revisiones.escalamiento.recibir',
        'revisiones.metricas.ver', 'revisiones.sla.ver', 'revisiones.bandeja.exportar'];

    /** Dirección/regional: vista de todas las bandejas, escalamientos y métricas (sin resolver casos operativos). */
    public const REVISIONES_DIRECCION = ['revisiones.bandeja.ver_todas', 'revisiones.escalamiento.recibir', 'revisiones.metricas.ver',
        'revisiones.sla.ver', 'revisiones.bandeja.exportar'];

    public const CREDITOS_CONSULTA = ['creditos.*.ver', 'creditos.liquidacion.cotizar'];

    /** Créditos — supervisión de sucursal: traspasos de cartera (crear) y solicitud de condonación. */
    public const CREDITOS_SUPERVISION = [...self::CREDITOS_CONSULTA, 'creditos.traspaso.crear', 'creditos.condonacion.solicitar', 'creditos.saldo_favor.aplicar'];

    /** Créditos — gerencia regional: autoriza/ejecuta traspasos y autoriza condonaciones (límites por monto). */
    public const CREDITOS_REGIONAL = [...self::CREDITOS_SUPERVISION, 'creditos.traspaso.autorizar', 'creditos.traspaso.ejecutar', 'creditos.condonacion.autorizar'];

    /** Riesgos — análisis: consultar buró, ver resumen y evaluar (analista de crédito, mesa de control). */
    public const RIESGOS_ANALISIS = [
        'riesgos.consulta.solicitar', 'riesgos.consulta.ver', 'riesgos.evaluacion.ejecutar', 'riesgos.evaluacion.ver',
        'riesgos.politica.ver', 'riesgos.alerta.ver', 'riesgos.lista.cribar', 'riesgos.coincidencia.ver', 'riesgos.proveedor.ver',
    ];

    /**
     * Caja personal de quien maneja efectivo (cada persona opera SU caja; caja.efectivo.operar
     * marca a los roles que mueven efectivo: los administrativos no lo tienen ni necesitan caja).
     */
    private const CAJA_PERSONAL = [
        'caja.efectivo.operar', 'caja.caja.ver', 'caja.sesion.abrir', 'caja.sesion.ver', 'caja.sesion.cerrar',
        'caja.sesion.iniciar_corte', 'caja.entrega.registrar', 'caja.entrega.ver', 'caja.movimiento.ver',
        'caja.arqueo.registrar', 'caja.comprobante.ver', 'caja.denominacion.ver', 'caja.transferencia.recibir',
    ];

    /**
     * @return array<string, array{descripcion: string, permisos: list<string>, excluir: list<string>}>
     */
    public static function definiciones(): array
    {
        $soloLectura = ['*.ver', '*.exportar'];

        return [
            'administrador_empresa' => [
                'descripcion' => 'Administra la empresa: estructura, usuarios, roles, límites y configuración.',
                'permisos' => ['*'],
                'excluir' => ['*.*.ver_propio', '*.*.descargar_propio', 'cliente.*'],
            ],
            'director' => [
                'descripcion' => 'Dirección: consulta global, aprobaciones y reportes.',
                'permisos' => [...$soloLectura, '*.aprobar', '*.rechazar', '*.autorizar', 'reportes.*', 'cortes.*', 'seguridad.delegacion.*',
                    // G0: la dirección publica versiones de producto (segregación: quien solicita la publicación no publica).
                    'productos.version.publicar', ...self::REVISIONES_DIRECCION],
                'excluir' => self::ADMINISTRACION_SEGURIDAD,
            ],
            'gerente_regional' => [
                'descripcion' => 'Gerencia de región: sucursales, nodos y operación de su región.',
                'permisos' => [...$soloLectura, '*.aprobar', '*.rechazar', 'organizacion.sucursal.*', 'organizacion.nodo.*',
                    'organizacion.geocerca.*', 'organizacion.horario.*', 'organizacion.dispositivo.*', 'cobranza.*', 'reportes.*', 'seguridad.delegacion.*',
                    'rutas.rotacion.autorizar', 'rutas.rotacion.ejecutar', 'rutas.cobertura.autorizar_entre_sucursales', ...self::GASTOS_AUTORIZADOR, ...self::CREDITOS_REGIONAL, ...self::REVISIONES_DIRECCION],
                'excluir' => self::ADMINISTRACION_SEGURIDAD,
            ],
            'gerente_sucursal' => [
                'descripcion' => 'Gerencia de sucursal: nodos, cajas, cobranza y originación de su sucursal.',
                'permisos' => [...$soloLectura, '*.aprobar', '*.rechazar', 'organizacion.nodo.*', 'organizacion.geocerca.*',
                    'organizacion.horario.*', 'organizacion.dispositivo.*', 'caja.*', 'cobranza.*', 'originacion.*', 'reportes.*', 'seguridad.delegacion.*',
                    // G5: autoriza las solicitudes de desembolso de su sucursal (límite por monto en limites_autorizacion).
                    'desembolsos.solicitud.autorizar', 'desembolsos.solicitud.ver', 'desembolsos.solicitud.rechazar',
                    ...self::RUTAS_SUPERVISION, 'rutas.cobertura.autorizar', 'rutas.rotacion.crear', 'rutas.rotacion.validar', ...self::GASTOS_AUTORIZADOR, ...self::CREDITOS_SUPERVISION, ...self::REVISIONES_SUPERVISION],
                'excluir' => [...self::ADMINISTRACION_SEGURIDAD, 'organizacion.nodo.crear', 'caja.reglas_contables.*'],
            ],
            'supervisor' => [
                'descripcion' => 'Supervisión de operación de campo y caja.',
                'permisos' => ['*.ver', 'cobranza.*', 'caja.arqueo.*', 'organizacion.dispositivo.ver', ...self::RUTAS_SUPERVISION, ...self::CREDITOS_SUPERVISION, ...self::REVISIONES_SUPERVISION],
                'excluir' => ['seguridad.*', 'organizacion.configuracion.*'],
            ],
            'analista_credito' => [
                'descripcion' => 'Análisis y evaluación de solicitudes de crédito.',
                'permisos' => ['originacion.*', ...self::RIESGOS_ANALISIS, 'personas.*.ver', 'personas.*.crear', 'personas.*.editar',
                    'productos.*.ver', 'creditos.*.ver', 'organizacion.sucursal.ver'],
                'excluir' => ['originacion.*.aprobar', 'originacion.comite.*'],
            ],
            'comite' => [
                'descripcion' => 'Integrante de comité de crédito.',
                'permisos' => ['originacion.*.ver', 'originacion.comite.*', 'originacion.dictamen.*', 'originacion.*.aprobar',
                    'originacion.*.rechazar', 'creditos.*.ver', 'personas.*.ver', 'riesgos.*.ver'],
                'excluir' => [],
            ],
            'ejecutivo' => [
                'descripcion' => 'Ejecutivo comercial: prospección, alta de personas y solicitudes.',
                'permisos' => ['personas.*', 'originacion.prospecto.*', 'originacion.solicitud.ver', 'originacion.solicitud.crear',
                    'originacion.solicitud.editar', 'originacion.solicitud.enviar_a_revision', 'productos.*.ver', 'creditos.*.ver', 'pagos.*.ver', 'organizacion.sucursal.ver', ...self::GASTOS_SOLICITANTE, ...self::CREDITOS_CONSULTA],
                'excluir' => ['personas.bloqueo.*', 'personas.*.eliminar'],
            ],
            'cajero' => [
                'descripcion' => 'Operación de caja: apertura/cierre, cobros y recibos.',
                'permisos' => ['caja.*', 'pagos.pago.*', 'pagos.recibo.*', 'creditos.*.ver', 'personas.*.ver',
                    'desembolsos.desembolso.ver', 'desembolsos.desembolso.ejecutar_efectivo', 'organizacion.nodo.ver',
                    // G4: quien recibe el efectivo de un fondeo en SU caja confirma la recepción.
                    'tesoreria.fondeo.ver', 'tesoreria.fondeo.confirmar_recepcion', ...self::GASTOS_PAGADOR],
                // Regla de dos personas: el cajero entrega efectivo, nunca lo recibe ni custodia bóvedas.
                'excluir' => ['caja.*.autorizar', 'caja.diferencia.*', 'pagos.pago.reversar', 'caja.entrega.recibir',
                    'caja.entrega.rechazar', 'caja.boveda.*', 'caja.resguardo.*', 'caja.asignacion.gestionar', 'caja.reglas_contables.*'],
            ],
            'coordinador_caja' => [
                'descripcion' => 'Coordinadora de caja y valores: recibe entregas de efectivo, custodia bóvedas, deposita y fondea cajas.',
                'permisos' => ['caja.efectivo.operar', 'caja.entrega.recibir', 'caja.entrega.rechazar', 'caja.entrega.ver', 'caja.entrega.exportar',
                    'caja.resguardo.*', 'caja.boveda.ver', 'caja.boveda.arquear', 'caja.boveda.traspasar', 'caja.boveda.depositar',
                    'caja.boveda.exportar', 'caja.deposito.registrar', 'caja.caja.ver', 'caja.sesion.abrir', 'caja.sesion.ver',
                    'caja.sesion.cerrar', 'caja.sesion.iniciar_corte', 'caja.movimiento.ver', 'caja.transferencia.*',
                    'caja.arqueo.ver', 'caja.arqueo.registrar', 'caja.comprobante.*', 'caja.denominacion.ver',
                    'caja.historial.ver', 'caja.corte.ver', 'tesoreria.remesa.*', 'tesoreria.fondeo.ver', 'tesoreria.fondeo.confirmar_recepcion', ...self::GASTOS_PAGADOR],
                'excluir' => [],
            ],
            'gestor' => [
                'descripcion' => 'Gestor de cobranza en campo (app móvil).',
                'permisos' => ['cobranza.*', 'pagos.pago.ver', 'pagos.pago.registrar_campo', 'pagos.pago.simular', 'desembolsos.desembolso.ejecutar_campo', 'creditos.*.ver', 'personas.*.ver', 'sincronizacion.*', 'organizacion.geocerca.ver',
                    ...self::CAJA_PERSONAL, ...self::RUTAS_GESTOR, ...self::CREDITOS_CONSULTA],
                'excluir' => ['cobranza.*.asignar', 'cobranza.*.exportar', 'cobranza.*.configurar'],
            ],
            'gestor_volante' => [
                'descripcion' => 'Gestor volante: cubre rutas de otros gestores; lo cobrado entra a SU propia caja.',
                // TODO(Cobranza/Créditos): lectura de cartera de toda la sucursal cuando esos catálogos la definan (docs/permisos.md).
                'permisos' => ['cobranza.*', 'pagos.pago.ver', 'pagos.pago.registrar_campo', 'pagos.pago.simular', 'desembolsos.desembolso.ejecutar_campo', 'creditos.*.ver', 'personas.*.ver', 'sincronizacion.*', 'organizacion.geocerca.ver',
                    ...self::CAJA_PERSONAL, ...self::RUTAS_GESTOR, ...self::CREDITOS_CONSULTA],
                'excluir' => ['cobranza.*.asignar', 'cobranza.*.exportar', 'cobranza.*.configurar'],
            ],
            'mesa_control' => [
                'descripcion' => 'Mesa de control: captura y valida datos y expedientes del cliente; aprueba o rechaza con motivo. Sin caja.',
                'permisos' => ['originacion.prospecto.ver', 'originacion.prospecto.editar', 'originacion.solicitud.ver', 'originacion.solicitud.editar',
                    'originacion.solicitud.completar_revision', 'originacion.solicitud.enviar_a_revision', 'originacion.solicitud.etiquetar',
                    'originacion.solicitud.marcar_lista', 'originacion.solicitud.aprobar', 'originacion.solicitud.rechazar',
                    'originacion.contrato.descargar', 'originacion.plantilla_contrato.ver',
                    'personas.persona.ver', 'personas.persona.editar', 'personas.persona.buscar', 'personas.cliente.ver', 'personas.cliente.editar',
                    'personas.cliente.buscar', 'personas.cliente.vista_integral', 'personas.documento.ver', 'personas.documento.subir',
                    'personas.documento.validar', 'personas.identificacion.*', 'personas.domicilio.*', 'personas.contacto.*',
                    'personas.referencia.*', 'personas.consentimiento.ver', 'personas.bloqueo.ver', ...self::RIESGOS_ANALISIS,
                    'revisiones.bandeja.ver_propia', 'revisiones.bandeja.ver_sucursal', 'revisiones.caso.tomar', 'revisiones.caso.resolver'],
                'excluir' => ['caja.*'],
            ],
            'tesorero' => [
                'descripcion' => 'Tesorería: bancos, fondeos, remesas y desembolsos.',
                'permisos' => ['tesoreria.*', 'desembolsos.*', 'caja.*.ver', 'caja.transferencia.*', 'pagos.conciliacion.*', 'pagos.*.ver',
                    // G10: registra los pagos recibidos por depósito o transferencia (estado de cuenta).
                    'pagos.pago.registrar_bancario', 'reportes.*'],
                'excluir' => [],
            ],
            'contador' => [
                'descripcion' => 'Contabilidad: pólizas, catálogos, periodos y cierres.',
                'permisos' => ['contabilidad.*', 'tesoreria.*.ver', 'reportes.*', 'cortes.*.ver', 'creditos.*.ver', 'pagos.*.ver', ...self::GASTOS_CONSULTA],
                'excluir' => [],
            ],
            'auditor' => [
                'descripcion' => 'Auditoría: solo lectura y exportación, incluida la bitácora y las sesiones de todos.',
                'permisos' => [...$soloLectura, 'seguridad.sesion.ver_todas'],
                'excluir' => ['*.*.ver_propio'],
            ],
            'cliente' => [
                'descripcion' => 'Cliente final en la app: solo sus propios datos.',
                'permisos' => ['*.*.ver_propio', '*.*.descargar_propio', 'cliente.*', 'creditos.cliente.consultar', 'comunicaciones.dispositivo_push.registrar_propio', 'comunicaciones.dispositivo_push.eliminar_propio'],
                'excluir' => [],
            ],
        ];
    }

    /**
     * @param  list<string>  $permisos  nombres disponibles
     * @return list<string>
     */
    public static function resolver(string $rol, array $permisos): array
    {
        $def = self::definiciones()[$rol] ?? null;

        if ($def === null) {
            return [];
        }

        return array_values(array_filter($permisos, static function (string $nombre) use ($def): bool {
            // Autoservicio de Comunicaciones (dispositivo push, notificaciones y preferencias propias) y de sesiones:
            // todos los roles base tienen usuarios con acceso app/web; prevalece sobre las exclusiones.
            if (fnmatch(self::AUTOSERVICIO_COMUNICACIONES, $nombre) || fnmatch(self::AUTOSERVICIO_SESIONES, $nombre)) {
                return true;
            }

            foreach ($def['excluir'] as $patron) {
                if (fnmatch($patron, $nombre)) {
                    return false;
                }
            }

            foreach ($def['permisos'] as $patron) {
                if (fnmatch($patron, $nombre)) {
                    return true;
                }
            }

            return false;
        }));
    }
}
