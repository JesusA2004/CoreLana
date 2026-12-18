import { ClipboardCheck, FileStack, ListChecks, UserPlus } from '@lucide/vue';
import type { GrupoNavegacion } from '@/lib/navegacion';

/**
 * Entradas de navegación de este módulo. Se fusionan en lib/navegacion.ts por título de grupo
 * (mismo título = mismo grupo). Solo pantallas que EXISTEN; `permiso` = el de su ruta web.
 */
export const GRUPOS: GrupoNavegacion[] = [
    {
        titulo: 'Originación',
        entradas: [
            {
                titulo: 'Solicitudes',
                href: '/originacion/solicitudes',
                icono: FileStack,
                permiso: 'originacion.solicitud.ver',
                palabras: [
                    'crédito',
                    'tablero',
                    'kanban',
                    'folio',
                    'dictamen',
                    'comité',
                    'contrato',
                ],
                atajo: 'G S',
            },
            {
                titulo: 'Prospectos',
                href: '/originacion/prospectos',
                icono: UserPlus,
                permiso: 'originacion.prospecto.ver',
                palabras: ['interesados', 'clientes potenciales'],
            },
            {
                titulo: 'Mesa de control',
                href: '/originacion/mesa-control',
                icono: ClipboardCheck,
                permiso: 'originacion.solicitud.validar_mesa',
                palabras: ['validar', 'revisar', 'rechazar', 'devolver'],
            },
            {
                titulo: 'Bandeja de revisiones',
                href: '/revisiones',
                icono: ListChecks,
                alguno: [
                    'revisiones.bandeja.ver_propia',
                    'revisiones.bandeja.ver_sucursal',
                    'revisiones.bandeja.ver_todas',
                ],
                palabras: [
                    'casos',
                    'pendientes',
                    'sla',
                    'diferencias',
                    'excepciones',
                ],
            },
        ],
    },
];
