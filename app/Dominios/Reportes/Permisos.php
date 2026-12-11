<?php

declare(strict_types=1);

namespace App\Dominios\Reportes;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos de Cortes y Reportes. Cada tipo de reporte tiene su propio permiso de
 * solicitud (`reportes.<tipo>.solicitar`, declarado por la DefinicionReporte); las definiciones que
 * otros dominios registren después deben declarar el suyo en el catálogo de su dominio.
 * Los cortes NUNCA se reabren: no existe permiso de reapertura (solo corte correctivo).
 */
final class Permisos implements CatalogoPermisos
{
    public const CALENDARIO_VER = 'reportes.calendario.ver';

    public const CALENDARIO_GESTIONAR = 'reportes.calendario.gestionar';

    public const PERIODO_CERRAR = 'reportes.periodo.cerrar';

    public const CORTE_VER = 'reportes.corte.ver';

    public const CORTE_CERRAR = 'reportes.corte.cerrar';

    public const CORTE_CORRECTIVO = 'reportes.corte.correctivo';

    public const SNAPSHOT_VER = 'reportes.snapshot.ver';

    public const KPI_VER = 'reportes.kpi.ver';

    public const KPI_GESTIONAR = 'reportes.kpi.gestionar';

    public const KPI_PUBLICAR = 'reportes.kpi.publicar';

    public const EQUIVALENCIA_VER = 'reportes.equivalencia.ver';

    public const EQUIVALENCIA_GESTIONAR = 'reportes.equivalencia.gestionar';

    public const SOLICITUD_VER_PROPIAS = 'reportes.solicitud.ver_propias';

    public const SOLICITUD_VER_TODAS = 'reportes.solicitud.ver_todas';

    public const SOLICITUD_DESCARGAR = 'reportes.solicitud.descargar';

    public const SOLICITUD_CANCELAR = 'reportes.solicitud.cancelar';

    public const SOLICITUD_CANCELAR_TODAS = 'reportes.solicitud.cancelar_todas';

    public const VISTA_VER = 'reportes.vista.ver';

    public const VISTA_GESTIONAR_PROPIAS = 'reportes.vista.gestionar_propias';

    public const VISTA_GESTIONAR_COMPARTIDAS = 'reportes.vista.gestionar_compartidas';

    public const EXPORTACION_LENDUS_PII = 'reportes.exportacion_lendus.pii';

    /** Permisos de solicitud por tipo de reporte (los que define este dominio). */
    public const REPORTE_GASTOS_LENDUS = 'reportes.gastos_lendus.solicitar';

    public const REPORTE_GASTOS_DETALLADO = 'reportes.gastos_detallado.solicitar';

    public const REPORTE_GASTOS_POR_CAJA = 'reportes.gastos_por_caja.solicitar';

    public const REPORTE_COSTO_POR_COLABORADOR = 'reportes.costo_por_colaborador.solicitar';

    public const REPORTE_COSTO_POR_SUCURSAL = 'reportes.costo_por_sucursal.solicitar';

    public const REPORTE_OPEX_POR_PERIODO = 'reportes.opex_por_periodo.solicitar';

    public const REPORTE_BITACORA = 'reportes.bitacora_reportes.solicitar';

    public const REPORTE_CARTERA_CORTE = 'reportes.cartera_corte.solicitar';

    public const REPORTE_COLOCACION_LENDUS = 'reportes.colocacion_lendus.solicitar';

    public const REPORTE_INGRESOS_LENDUS = 'reportes.ingresos_cobranza_lendus.solicitar';

    public const REPORTE_SALDOS_LENDUS = 'reportes.saldos_lendus.solicitar';

    public const REPORTE_EMPLEADOS_LENDUS = 'reportes.empleados_lendus.solicitar';

    public static function definiciones(): array
    {
        return [
            self::CALENDARIO_VER => ['descripcion' => 'Consultar calendarios y periodos de reporte'],
            self::CALENDARIO_GESTIONAR => ['descripcion' => 'Crear, configurar y generar calendarios de periodos de reporte (P01–P13, mes natural…)'],
            self::PERIODO_CERRAR => ['descripcion' => 'Cerrar periodos de reporte', 'sensible' => true],
            self::CORTE_VER => ['descripcion' => 'Consultar cortes y su historial'],
            self::CORTE_CERRAR => ['descripcion' => 'Cerrar cortes (asigna movimientos y genera snapshots inmutables)', 'sensible' => true],
            self::CORTE_CORRECTIVO => ['descripcion' => 'Registrar un corte correctivo que referencia a un corte cerrado', 'sensible' => true],
            self::SNAPSHOT_VER => ['descripcion' => 'Consultar snapshots y agregados de cartera por corte'],
            self::KPI_VER => ['descripcion' => 'Consultar definiciones de KPI versionadas'],
            self::KPI_GESTIONAR => ['descripcion' => 'Crear y editar borradores de definiciones de KPI'],
            self::KPI_PUBLICAR => ['descripcion' => 'Publicar o retirar definiciones de KPI', 'sensible' => true],
            self::EQUIVALENCIA_VER => ['descripcion' => 'Consultar equivalencias de catálogos Lendus'],
            self::EQUIVALENCIA_GESTIONAR => ['descripcion' => 'Crear, editar y desactivar equivalencias de catálogos Lendus'],
            self::SOLICITUD_VER_PROPIAS => ['descripcion' => 'Consultar el estado y progreso de mis reportes'],
            self::SOLICITUD_VER_TODAS => ['descripcion' => 'Consultar los reportes solicitados por cualquier usuario de la empresa'],
            self::SOLICITUD_DESCARGAR => ['descripcion' => 'Descargar archivos de reportes (enlace temporal)', 'sensible' => true],
            self::SOLICITUD_CANCELAR => ['descripcion' => 'Cancelar mis reportes en cola o en proceso'],
            self::SOLICITUD_CANCELAR_TODAS => ['descripcion' => 'Cancelar reportes de cualquier usuario', 'sensible' => true],
            self::VISTA_VER => ['descripcion' => 'Consultar diseños de reporte compartidos y propios'],
            self::VISTA_GESTIONAR_PROPIAS => ['descripcion' => 'Crear y editar mis diseños privados de reporte'],
            self::VISTA_GESTIONAR_COMPARTIDAS => ['descripcion' => 'Crear y editar diseños de reporte compartidos de la empresa'],
            self::EXPORTACION_LENDUS_PII => ['descripcion' => 'Incluir PII completa (teléfono, dirección, RFC) en exportaciones compatibles Lendus', 'sensible' => true],
            self::REPORTE_GASTOS_LENDUS => ['descripcion' => 'Solicitar la exportación de gastos compatible Lendus', 'sensible' => true],
            self::REPORTE_GASTOS_DETALLADO => ['descripcion' => 'Solicitar el reporte detallado de gastos'],
            self::REPORTE_GASTOS_POR_CAJA => ['descripcion' => 'Solicitar el reporte de gastos por caja'],
            self::REPORTE_COSTO_POR_COLABORADOR => ['descripcion' => 'Solicitar el costo por colaborador (cuánto cuesta cada gestor)'],
            self::REPORTE_COSTO_POR_SUCURSAL => ['descripcion' => 'Solicitar el costo por sucursal'],
            self::REPORTE_OPEX_POR_PERIODO => ['descripcion' => 'Solicitar el OPEX por periodo de reporte (P01–P13 o mes natural)'],
            self::REPORTE_BITACORA => ['descripcion' => 'Solicitar la bitácora de reportes generados'],
            self::REPORTE_CARTERA_CORTE => ['descripcion' => 'Solicitar la cartera de un corte cerrado (desde snapshots)'],
            self::REPORTE_COLOCACION_LENDUS => ['descripcion' => 'Solicitar la exportación de colocación compatible Lendus', 'sensible' => true],
            self::REPORTE_INGRESOS_LENDUS => ['descripcion' => 'Solicitar la exportación de ingresos de cobranza compatible Lendus', 'sensible' => true],
            self::REPORTE_SALDOS_LENDUS => ['descripcion' => 'Solicitar el analítico de saldos compatible Lendus', 'sensible' => true],
            self::REPORTE_EMPLEADOS_LENDUS => ['descripcion' => 'Solicitar el reporte de empleados compatible Lendus', 'sensible' => true],
        ];
    }
}
