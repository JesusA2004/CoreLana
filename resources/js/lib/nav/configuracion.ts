import { DatabaseZap, ReceiptText } from '@lucide/vue';
import type { GrupoNavegacion } from '@/lib/navegacion';

/**
 * Entradas de navegación de este módulo. Se fusionan en lib/navegacion.ts por título de grupo
 * (mismo título = mismo grupo). Solo pantallas que EXISTEN; `permiso` = el de su ruta web.
 */
export const GRUPOS: GrupoNavegacion[] = [
    {
        titulo: 'Configuración',
        entradas: [
            {
                titulo: 'Tickets',
                href: '/impresion/plantillas',
                icono: ReceiptText,
                permiso: 'impresion.plantilla.ver',
                palabras: [
                    'estudio',
                    'plantilla',
                    'impresora',
                    'recibo',
                    'bluetooth',
                    'logo',
                ],
            },
            {
                titulo: 'Migración',
                href: '/migracion',
                icono: DatabaseZap,
                permiso: 'migracion.lote.ver',
                palabras: ['lendus', 'importar', 'carga', 'conciliación'],
            },
        ],
    },
];
