import type { LucideIcon } from '@lucide/vue';
import {
    Archive,
    HandCoins,
    House,
    Inbox,
    Landmark,
    MonitorSmartphone,
    Store,
} from '@lucide/vue';
import { tieneAlguno, tienePermiso } from '@/composables/usePuede';
import { GRUPOS as ADMINISTRACION } from '@/lib/nav/administracion';
import { GRUPOS as CAMPO } from '@/lib/nav/campo';
import { GRUPOS as CONFIGURACION } from '@/lib/nav/configuracion';
import { GRUPOS as ORIGINACION } from '@/lib/nav/originacion';
import { GRUPOS as REPORTES } from '@/lib/nav/reportes';

/**
 * Navegación por módulo (docs/diseno-ui.md §5.1). Solo se listan pantallas que EXISTEN;
 * cada entrada declara el permiso de su página (el mismo que exige la ruta web) y se
 * filtra con los permisos efectivos del usuario.
 */
export type EntradaNavegacion = {
    titulo: string;
    href: string;
    icono: LucideIcon;
    /** Requiere este permiso… */
    permiso?: string;
    /** …o alguno de estos. */
    alguno?: string[];
    palabras?: string[];
    atajo?: string;
};

export type GrupoNavegacion = {
    titulo: string;
    entradas: EntradaNavegacion[];
};

const BASE: GrupoNavegacion[] = [
    {
        titulo: 'General',
        entradas: [{ titulo: 'Inicio', href: '/inicio', icono: House, palabras: ['tablero', 'dashboard', 'kpi'] }],
    },
    {
        titulo: 'Caja y valores',
        entradas: [
            {
                titulo: 'Mi caja',
                href: '/caja',
                icono: Store,
                permiso: 'caja.caja.ver',
                palabras: ['abrir', 'cerrar', 'arqueo', 'corte', 'entrega'],
            },
            {
                titulo: 'Mesa de cobro',
                href: '/pagos/mesa-cobro',
                icono: HandCoins,
                permiso: 'pagos.pago.registrar_caja',
                palabras: ['cobrar', 'pago', 'recibo'],
                atajo: 'G P',
            },
            {
                titulo: 'Recepción de efectivo',
                href: '/caja/recepcion',
                icono: Inbox,
                permiso: 'caja.entrega.ver',
                palabras: ['coordinadora', 'entregas', 'recibir'],
            },
            {
                titulo: 'Bóvedas',
                href: '/caja/bovedas',
                icono: Archive,
                permiso: 'caja.boveda.ver',
                palabras: ['resguardo', 'valores'],
            },
        ],
    },
    {
        titulo: 'Cartera',
        entradas: [
            {
                titulo: 'Créditos',
                href: '/creditos',
                icono: Landmark,
                permiso: 'creditos.credito.ver',
                palabras: ['cartera', 'contrato', 'saldo'],
                atajo: 'G R',
            },
        ],
    },
    {
        titulo: 'Mi cuenta',
        entradas: [
            {
                titulo: 'Mis sesiones',
                href: '/cuenta/sesiones',
                icono: MonitorSmartphone,
                permiso: 'seguridad.sesion.ver_propias',
                palabras: ['dispositivos', 'seguridad'],
            },
        ],
    },
];

/** Orden de los grupos en la barra lateral; los no listados van al final. */
const ORDEN_GRUPOS = [
    'General',
    'Originación',
    'Caja y valores',
    'Cartera',
    'Cobranza y campo',
    'Gastos',
    'Reportes',
    'Personas',
    'Administración',
    'Configuración',
    'Mi cuenta',
];

export function fusionarGrupos(...listas: GrupoNavegacion[][]): GrupoNavegacion[] {
    const mapa = new Map<string, EntradaNavegacion[]>();

    for (const g of listas.flat()) {
        mapa.set(g.titulo, [...(mapa.get(g.titulo) ?? []), ...g.entradas]);
    }

    const posicion = (t: string): number => {
        const i = ORDEN_GRUPOS.indexOf(t);

        return i === -1 ? ORDEN_GRUPOS.length : i;
    };

    return [...mapa.entries()]
        .map(([titulo, entradas]) => ({ titulo, entradas }))
        .sort((a, b) => posicion(a.titulo) - posicion(b.titulo));
}

export const NAVEGACION: GrupoNavegacion[] = fusionarGrupos(BASE, ORIGINACION, CAMPO, REPORTES, ADMINISTRACION, CONFIGURACION);

export function entradaPermitida(
    entrada: EntradaNavegacion,
    permisos: readonly string[],
    superadmin = false,
): boolean {
    if (entrada.permiso && !tienePermiso(permisos, entrada.permiso, superadmin)) {
        return false;
    }

    if (entrada.alguno && !tieneAlguno(permisos, entrada.alguno, superadmin)) {
        return false;
    }

    return true;
}

export function navegacionPermitida(permisos: readonly string[], superadmin = false): GrupoNavegacion[] {
    return NAVEGACION.map((g) => ({
        ...g,
        entradas: g.entradas.filter((e) => entradaPermitida(e, permisos, superadmin)),
    })).filter((g) => g.entradas.length > 0);
}
