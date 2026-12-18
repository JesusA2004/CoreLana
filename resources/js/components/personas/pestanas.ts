import { IdCard, UsersRound } from '@lucide/vue';
import type { PestanaModulo } from '@/components/seguridad/PestanasModulo.vue';

/** Pantallas del módulo Personas; el permiso es el mismo que exige cada ruta web. */
export const PESTANAS_PERSONAS: PestanaModulo[] = [
    {
        titulo: 'Personas',
        href: '/personas',
        icono: IdCard,
        permiso: 'personas.persona.buscar',
    },
    {
        titulo: 'Colaboradores',
        href: '/personas/colaboradores',
        icono: UsersRound,
        permiso: 'personas.colaborador.ver',
    },
];
