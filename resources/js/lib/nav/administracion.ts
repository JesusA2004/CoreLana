import {
    CalendarClock,
    Gauge,
    IdCard,
    KeyRound,
    Network,
    UsersRound,
} from '@lucide/vue';
import type { GrupoNavegacion } from '@/lib/navegacion';

/**
 * Entradas de navegación de Personas y Administración (Seguridad). Se fusionan en
 * lib/navegacion.ts por título de grupo. `permiso` = el de su ruta web.
 */
export const GRUPOS: GrupoNavegacion[] = [
    {
        titulo: 'Personas',
        entradas: [
            {
                titulo: 'Personas',
                href: '/personas',
                icono: IdCard,
                permiso: 'personas.persona.buscar',
                palabras: [
                    'clientes',
                    'curp',
                    'rfc',
                    'bloqueos',
                    'vista integral',
                    'expediente',
                ],
            },
            {
                titulo: 'Colaboradores',
                href: '/personas/colaboradores',
                icono: UsersRound,
                permiso: 'personas.colaborador.ver',
                palabras: ['empleados', 'people', 'baja', 'puestos'],
            },
        ],
    },
    {
        titulo: 'Administración',
        entradas: [
            {
                titulo: 'Usuarios',
                href: '/seguridad/usuarios',
                icono: UsersRound,
                permiso: 'seguridad.asignacion.ver',
                palabras: ['accesos', 'sesiones', 'baja', 'roles'],
            },
            {
                titulo: 'Roles y permisos',
                href: '/seguridad/roles',
                icono: KeyRound,
                permiso: 'seguridad.rol.ver',
                palabras: ['matriz', 'perfiles', 'seguridad'],
            },
            {
                titulo: 'Ámbitos',
                href: '/seguridad/asignaciones',
                icono: Network,
                permiso: 'seguridad.asignacion.ver',
                palabras: ['asignaciones', 'sucursal', 'región', 'zona'],
            },
            {
                titulo: 'Límites por monto',
                href: '/seguridad/limites',
                icono: Gauge,
                permiso: 'seguridad.limite.ver',
                palabras: ['autorización', 'tope', 'monto'],
            },
            {
                titulo: 'Delegaciones',
                href: '/seguridad/delegaciones',
                icono: CalendarClock,
                permiso: 'seguridad.delegacion.ver',
                palabras: ['vacaciones', 'suplencia'],
            },
        ],
    },
];
