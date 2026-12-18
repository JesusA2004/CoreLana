import { CalendarRange, ChartColumn, FileSpreadsheet, Receipt } from '@lucide/vue';
import type { GrupoNavegacion } from '@/lib/navegacion';

/**
 * Entradas de navegación de este módulo. Se fusionan en lib/navegacion.ts por título de grupo
 * (mismo título = mismo grupo). Solo pantallas que EXISTEN; `permiso` = el de su ruta web.
 */
export const GRUPOS: GrupoNavegacion[] = [
    {
        titulo: 'Gastos',
        entradas: [
            {
                titulo: 'Gastos',
                href: '/gastos',
                icono: Receipt,
                permiso: 'gastos.gasto.ver',
                palabras: ['egresos', 'opex', 'comprobante', 'prorrateo', 'autorizar gasto'],
            },
            {
                titulo: 'Resumen de gastos',
                href: '/gastos/resumen',
                icono: ChartColumn,
                permiso: 'gastos.reporte.ver',
                palabras: ['costo por colaborador', 'opex', 'ebitda', 'lendus'],
            },
        ],
    },
    {
        titulo: 'Reportes',
        entradas: [
            {
                titulo: 'Reportes',
                href: '/reportes',
                icono: FileSpreadsheet,
                permiso: 'reportes.solicitud.ver_propias',
                palabras: ['excel', 'exportar', 'lendus', 'descargar', 'colocación', 'saldos'],
            },
            {
                titulo: 'Cortes',
                href: '/reportes/cortes',
                icono: CalendarRange,
                permiso: 'reportes.corte.ver',
                palabras: ['corte de cartera', 'snapshot', 'cierre'],
            },
        ],
    },
];
