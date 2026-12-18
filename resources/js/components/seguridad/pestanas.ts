import {
    CalendarClock,
    Gauge,
    KeyRound,
    Network,
    UsersRound,
} from '@lucide/vue';
import type { PestanaModulo } from './PestanasModulo.vue';

/** Pantallas de Administración (Seguridad); el permiso es el mismo que exige cada ruta web. */
export const PESTANAS_SEGURIDAD: PestanaModulo[] = [
    {
        titulo: 'Usuarios',
        href: '/seguridad/usuarios',
        icono: UsersRound,
        permiso: 'seguridad.asignacion.ver',
    },
    {
        titulo: 'Roles y permisos',
        href: '/seguridad/roles',
        icono: KeyRound,
        permiso: 'seguridad.rol.ver',
    },
    {
        titulo: 'Ámbitos',
        href: '/seguridad/asignaciones',
        icono: Network,
        permiso: 'seguridad.asignacion.ver',
    },
    {
        titulo: 'Límites por monto',
        href: '/seguridad/limites',
        icono: Gauge,
        permiso: 'seguridad.limite.ver',
    },
    {
        titulo: 'Delegaciones',
        href: '/seguridad/delegaciones',
        icono: CalendarClock,
        permiso: 'seguridad.delegacion.ver',
    },
];
