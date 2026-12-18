import { ArrowRightLeft, CalendarClock, ChartColumn, Handshake, ListOrdered, MapPinned, Repeat2, UserRoundCog } from '@lucide/vue';
import type { GrupoNavegacion } from '@/lib/navegacion';

/**
 * Entradas de navegación de este módulo. Se fusionan en lib/navegacion.ts por título de grupo
 * (mismo título = mismo grupo). Solo pantallas que EXISTEN; `permiso` = el de su ruta web.
 */
export const GRUPOS: GrupoNavegacion[] = [
    {
        titulo: 'Cobranza y campo',
        entradas: [
            {
                titulo: 'Cola del día',
                href: '/cobranza/cola',
                icono: ListOrdered,
                alguno: ['cobranza.cola.ver_equipo', 'cobranza.cola.ver_propia'],
                palabras: ['cobros', 'gestor', 'prioridad', 'hoy'],
            },
            {
                titulo: 'Mapa de campo',
                href: '/rutas/mapa',
                icono: MapPinned,
                permiso: 'rutas.ubicacion.ver_equipo',
                palabras: ['gps', 'jornadas', 'ubicación', 'alertas', 'geocerca'],
            },
            {
                titulo: 'Promesas de pago',
                href: '/cobranza/promesas',
                icono: CalendarClock,
                permiso: 'cobranza.promesa.ver',
                palabras: ['compromiso', 'promesa'],
            },
            {
                titulo: 'Convenios de pago',
                href: '/cobranza/convenios',
                icono: Handshake,
                permiso: 'cobranza.convenio.ver',
                palabras: ['acuerdo', 'convenio'],
            },
            {
                titulo: 'Efectividad',
                href: '/cobranza/efectividad',
                icono: ChartColumn,
                permiso: 'cobranza.efectividad.ver_equipo',
                palabras: ['metas', 'kpi', 'ranking', 'gestores'],
            },
            {
                titulo: 'Traspasos de cartera',
                href: '/cobranza/traspasos',
                icono: ArrowRightLeft,
                permiso: 'creditos.traspaso.ver',
                palabras: ['mover cartera', 'reasignar', 'baja'],
            },
            {
                titulo: 'Rotaciones de rutas',
                href: '/rutas/rotaciones',
                icono: Repeat2,
                permiso: 'rutas.rotacion.ver',
                palabras: ['rotar', 'cadena', 'ciclo'],
            },
            {
                titulo: 'Coberturas del volante',
                href: '/rutas/coberturas',
                icono: UserRoundCog,
                permiso: 'rutas.cobertura.ver',
                palabras: ['volante', 'ausencia', 'vacaciones', 'suplir'],
            },
        ],
    },
];
