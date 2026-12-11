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
                    'organizacion.geocerca.*', 'organizacion.horario.*', 'organizacion.dispositivo.*', 'cobranza.*', 'reportes.*', 'seguridad.delegacion.*'],
                'excluir' => self::ADMINISTRACION_SEGURIDAD,
            ],
            'gerente_sucursal' => [
                'descripcion' => 'Gerencia de sucursal: nodos, cajas, cobranza y originación de su sucursal.',
                'permisos' => [...$soloLectura, '*.aprobar', '*.rechazar', 'organizacion.nodo.*', 'organizacion.geocerca.*',
                    'organizacion.horario.*', 'organizacion.dispositivo.*', 'caja.*', 'cobranza.*', 'originacion.*', 'reportes.*', 'seguridad.delegacion.*'],
                'excluir' => [...self::ADMINISTRACION_SEGURIDAD, 'organizacion.nodo.crear'],
            ],
            'supervisor' => [
                'descripcion' => 'Supervisión de operación de campo y caja.',
                'permisos' => ['*.ver', 'cobranza.*', 'caja.arqueo.*', 'organizacion.dispositivo.ver'],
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
                'excluir' => ['caja.*.autorizar', 'caja.diferencia.*', 'pagos.pago.reversar'],
            ],
            'gestor' => [
                'descripcion' => 'Gestor de cobranza en campo (app móvil).',
                'permisos' => ['cobranza.*', 'pagos.pago.ver', 'pagos.pago.registrar', 'creditos.*.ver', 'personas.*.ver', 'sincronizacion.*', 'organizacion.geocerca.ver'],
                'excluir' => ['cobranza.*.asignar', 'cobranza.*.exportar', 'cobranza.*.configurar'],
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
