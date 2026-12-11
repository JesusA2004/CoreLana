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
        'seguridad.sesion.revocar', 'organizacion.configuracion.editar', 'organizacion.modulo.activar',
        'organizacion.modulo.desactivar', 'organizacion.empresa.editar',
    ];

    /** Rutas en campo del propio gestor (fijo o volante): su jornada, rastreo, visitas y rutas. */
    public const RUTAS_GESTOR = [
        'rutas.jornada.iniciar', 'rutas.jornada.cerrar', 'rutas.jornada.ver_propia', 'rutas.rastreo.registrar',
        'rutas.visita.registrar', 'rutas.evidencia.subir', 'rutas.ruta.ver_propia', 'rutas.ruta.ver_cobertura',
    ];

    /** Supervisión de equipo en Rutas (supervisor y gerente de sucursal). */
    public const RUTAS_SUPERVISION = [
        'rutas.ubicacion.ver_equipo', 'rutas.recorrido.ver', 'rutas.alerta.ver', 'rutas.alerta.gestionar',
        'rutas.cobertura.ver', 'rutas.cobertura.crear', 'rutas.cobertura.finalizar', 'rutas.ruta.ver',
    ];

    /** Permisos `_propio` de Comunicaciones que reciben TODOS los roles base. */
    public const AUTOSERVICIO_COMUNICACIONES = 'comunicaciones.*.*_propio';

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
                'permisos' => [...$soloLectura, '*.aprobar', '*.rechazar', '*.autorizar', 'reportes.*', 'cortes.*', 'seguridad.delegacion.*'],
                'excluir' => self::ADMINISTRACION_SEGURIDAD,
            ],
            'gerente_regional' => [
                'descripcion' => 'Gerencia de región: sucursales, nodos y operación de su región.',
                'permisos' => [...$soloLectura, '*.aprobar', '*.rechazar', 'organizacion.sucursal.*', 'organizacion.nodo.*',
                    'organizacion.geocerca.*', 'organizacion.horario.*', 'organizacion.dispositivo.*', 'cobranza.*', 'reportes.*', 'seguridad.delegacion.*',
                    'rutas.rotacion.autorizar', 'rutas.rotacion.ejecutar', 'rutas.cobertura.autorizar_entre_sucursales'],
                'excluir' => self::ADMINISTRACION_SEGURIDAD,
            ],
            'gerente_sucursal' => [
                'descripcion' => 'Gerencia de sucursal: nodos, cajas, cobranza y originación de su sucursal.',
                'permisos' => [...$soloLectura, '*.aprobar', '*.rechazar', 'organizacion.nodo.*', 'organizacion.geocerca.*',
                    'organizacion.horario.*', 'organizacion.dispositivo.*', 'caja.*', 'cobranza.*', 'originacion.*', 'reportes.*', 'seguridad.delegacion.*',
                    ...self::RUTAS_SUPERVISION, 'rutas.cobertura.autorizar', 'rutas.rotacion.crear', 'rutas.rotacion.validar'],
                'excluir' => [...self::ADMINISTRACION_SEGURIDAD, 'organizacion.nodo.crear'],
            ],
            'supervisor' => [
                'descripcion' => 'Supervisión de operación de campo y caja.',
                'permisos' => ['*.ver', 'cobranza.*', 'caja.arqueo.*', 'organizacion.dispositivo.ver', ...self::RUTAS_SUPERVISION],
                'excluir' => ['seguridad.*', 'organizacion.configuracion.*'],
            ],
            'analista_credito' => [
                'descripcion' => 'Análisis y evaluación de solicitudes de crédito.',
                'permisos' => ['originacion.*', 'riesgos.*', 'personas.*.ver', 'personas.*.crear', 'personas.*.editar',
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
                    'originacion.solicitud.editar', 'productos.*.ver', 'creditos.*.ver', 'pagos.*.ver', 'organizacion.sucursal.ver'],
                'excluir' => ['personas.bloqueo.*', 'personas.*.eliminar'],
            ],
            'cajero' => [
                'descripcion' => 'Operación de caja: apertura/cierre, cobros y recibos.',
                'permisos' => ['caja.*', 'pagos.pago.*', 'pagos.recibo.*', 'creditos.*.ver', 'personas.*.ver',
                    'desembolsos.desembolso.ver', 'desembolsos.desembolso.ejecutar', 'organizacion.nodo.ver'],
                // Regla de dos personas: el cajero entrega efectivo, nunca lo recibe ni custodia bóvedas.
                'excluir' => ['caja.*.autorizar', 'caja.diferencia.*', 'pagos.pago.reversar', 'caja.entrega.recibir',
                    'caja.entrega.rechazar', 'caja.boveda.*', 'caja.resguardo.*', 'caja.asignacion.gestionar'],
            ],
            'coordinador_caja' => [
                'descripcion' => 'Coordinadora de caja y valores: recibe entregas de efectivo, custodia bóvedas, deposita y fondea cajas.',
                'permisos' => ['caja.efectivo.operar', 'caja.entrega.recibir', 'caja.entrega.rechazar', 'caja.entrega.ver', 'caja.entrega.exportar',
                    'caja.resguardo.*', 'caja.boveda.ver', 'caja.boveda.arquear', 'caja.boveda.traspasar', 'caja.boveda.depositar',
                    'caja.boveda.exportar', 'caja.deposito.registrar', 'caja.caja.ver', 'caja.sesion.abrir', 'caja.sesion.ver',
                    'caja.sesion.cerrar', 'caja.sesion.iniciar_corte', 'caja.movimiento.ver', 'caja.transferencia.*',
                    'caja.arqueo.ver', 'caja.arqueo.registrar', 'caja.comprobante.*', 'caja.denominacion.ver',
                    'caja.historial.ver', 'caja.corte.ver', 'tesoreria.remesa.*'],
                'excluir' => [],
            ],
            'gestor' => [
                'descripcion' => 'Gestor de cobranza en campo (app móvil).',
                'permisos' => ['cobranza.*', 'pagos.pago.ver', 'pagos.pago.registrar', 'creditos.*.ver', 'personas.*.ver', 'sincronizacion.*', 'organizacion.geocerca.ver',
                    ...self::CAJA_PERSONAL, ...self::RUTAS_GESTOR],
                'excluir' => ['cobranza.*.asignar', 'cobranza.*.exportar', 'cobranza.*.configurar'],
            ],
            'gestor_volante' => [
                'descripcion' => 'Gestor volante: cubre rutas de otros gestores; lo cobrado entra a SU propia caja.',
                // TODO(Cobranza/Créditos): lectura de cartera de toda la sucursal cuando esos catálogos la definan (docs/permisos.md).
                'permisos' => ['cobranza.*', 'pagos.pago.ver', 'pagos.pago.registrar', 'creditos.*.ver', 'personas.*.ver', 'sincronizacion.*', 'organizacion.geocerca.ver',
                    ...self::CAJA_PERSONAL, ...self::RUTAS_GESTOR],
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
                    'personas.referencia.*', 'personas.consentimiento.ver', 'personas.bloqueo.ver'],
                'excluir' => ['caja.*'],
            ],
            'tesorero' => [
                'descripcion' => 'Tesorería: bancos, fondeos, remesas y desembolsos.',
                'permisos' => ['tesoreria.*', 'desembolsos.*', 'caja.*.ver', 'caja.transferencia.*', 'pagos.conciliacion.*', 'pagos.*.ver', 'reportes.*'],
                'excluir' => [],
            ],
            'contador' => [
                'descripcion' => 'Contabilidad: pólizas, catálogos, periodos y cierres.',
                'permisos' => ['contabilidad.*', 'tesoreria.*.ver', 'reportes.*', 'cortes.*.ver', 'creditos.*.ver', 'pagos.*.ver'],
                'excluir' => [],
            ],
            'auditor' => [
                'descripcion' => 'Auditoría: solo lectura y exportación, incluida la bitácora.',
                'permisos' => $soloLectura,
                'excluir' => ['*.*.ver_propio'],
            ],
            'cliente' => [
                'descripcion' => 'Cliente final en la app: solo sus propios datos.',
                'permisos' => ['*.*.ver_propio', '*.*.descargar_propio', 'cliente.*'],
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
            // Autoservicio de Comunicaciones (dispositivo push, notificaciones y preferencias propias):
            // todos los roles base tienen usuarios con acceso app/web; prevalece sobre las exclusiones.
            if (fnmatch(self::AUTOSERVICIO_COMUNICACIONES, $nombre)) {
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
