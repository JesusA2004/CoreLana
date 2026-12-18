import type { EstadoGasto } from '@/lib/api/gastos';
import type { RolEstado } from '@/lib/estados';

/** Flujo del gasto (EstadoGasto::siguientes en el backend). */
export const PASOS: { estado: EstadoGasto; etiqueta: string }[] = [
    { estado: 'borrador', etiqueta: 'Borrador' },
    { estado: 'solicitado', etiqueta: 'Solicitado' },
    { estado: 'autorizado', etiqueta: 'Autorizado' },
    { estado: 'pagado', etiqueta: 'Pagado' },
    { estado: 'comprobado', etiqueta: 'Comprobado' },
];

export const ROL_ESTADO: Record<EstadoGasto, RolEstado> = {
    borrador: 'neutro',
    solicitado: 'pendiente',
    autorizado: 'info',
    pagado: 'positivo',
    comprobado: 'positivo',
    rechazado: 'negativo',
    cancelado: 'revertido',
    reversado: 'revertido',
};

export function indicePaso(estado: EstadoGasto): number {
    const i = PASOS.findIndex((p) => p.estado === estado);

    return i === -1 ? -1 : i;
}
