/**
 * Catálogo único estado → (rol de color, etiqueta). Un solo lugar define cómo se ve
 * cada estado en toda la app (docs/diseno-ui.md §4 InsigniaEstado). Los valores son los
 * de los Enums del backend; un estado desconocido se muestra neutro con su texto humanizado.
 */

export type RolEstado = 'positivo' | 'negativo' | 'vencido' | 'pendiente' | 'revertido' | 'info' | 'neutro';

type Definicion = { rol: RolEstado; etiqueta?: string };

const CATALOGO: Record<string, Definicion> = {
    // Genéricos
    activo: { rol: 'positivo' },
    activa: { rol: 'positivo' },
    inactivo: { rol: 'neutro' },
    inactiva: { rol: 'neutro' },
    pendiente: { rol: 'pendiente' },
    en_revision: { rol: 'pendiente', etiqueta: 'En revisión' },
    en_proceso: { rol: 'info', etiqueta: 'En proceso' },
    procesando: { rol: 'info' },
    completado: { rol: 'positivo' },
    completada: { rol: 'positivo' },
    terminado: { rol: 'positivo' },
    fallido: { rol: 'negativo' },
    fallida: { rol: 'negativo' },
    error: { rol: 'negativo' },
    cancelado: { rol: 'revertido' },
    cancelada: { rol: 'revertido' },
    rechazado: { rol: 'negativo' },
    rechazada: { rol: 'negativo' },
    autorizado: { rol: 'positivo' },
    autorizada: { rol: 'positivo' },
    aprobado: { rol: 'positivo' },
    aprobada: { rol: 'positivo' },
    revertido: { rol: 'revertido' },
    reversado: { rol: 'revertido' },
    reversada: { rol: 'revertido' },
    bloqueada: { rol: 'negativo' },
    bloqueado: { rol: 'negativo' },
    // Caja
    abierta: { rol: 'positivo' },
    cerrada: { rol: 'neutro' },
    en_corte: { rol: 'pendiente', etiqueta: 'En corte' },
    continuidad: { rol: 'pendiente', etiqueta: 'Continuidad' },
    pendiente_entrega: { rol: 'pendiente', etiqueta: 'Pendiente de entrega' },
    entregada: { rol: 'info' },
    recibida: { rol: 'positivo' },
    recibida_con_diferencia: { rol: 'negativo', etiqueta: 'Recibida con diferencia' },
    depositada: { rol: 'positivo' },
    trasladada: { rol: 'info' },
    en_transito: { rol: 'pendiente', etiqueta: 'En tránsito' },
    justificada: { rol: 'info' },
    // Créditos
    vigente: { rol: 'positivo' },
    al_corriente: { rol: 'positivo', etiqueta: 'Al corriente' },
    vencido: { rol: 'vencido' },
    vencida: { rol: 'vencido' },
    en_mora: { rol: 'vencido', etiqueta: 'En mora' },
    liquidado: { rol: 'info' },
    liquidada: { rol: 'info' },
    castigado: { rol: 'negativo' },
    reestructurado: { rol: 'revertido' },
    renovado: { rol: 'info' },
    por_desembolsar: { rol: 'pendiente', etiqueta: 'Por desembolsar' },
    pagada: { rol: 'positivo' },
    pagado: { rol: 'positivo' },
    parcial: { rol: 'pendiente' },
    exigible: { rol: 'pendiente' },
    futura: { rol: 'neutro' },
    // Pagos
    aplicado: { rol: 'positivo' },
    aplicada: { rol: 'positivo' },
    por_aplicar: { rol: 'pendiente', etiqueta: 'Por aplicar' },
    recibido: { rol: 'info' },
};

export function humanizar(valor: string): string {
    const texto = valor.replace(/[_-]+/g, ' ').trim();

    return texto.charAt(0).toUpperCase() + texto.slice(1);
}

export function definicionEstado(estado: string | null | undefined): { rol: RolEstado; etiqueta: string } {
    if (!estado) {
        return { rol: 'neutro', etiqueta: '—' };
    }

    const def = CATALOGO[estado.toLowerCase()];

    return { rol: def?.rol ?? 'neutro', etiqueta: def?.etiqueta ?? humanizar(estado) };
}

export const CLASES_ROL: Record<RolEstado, string> = {
    positivo: 'bg-positivo-tenue text-positivo',
    negativo: 'bg-negativo-tenue text-negativo',
    vencido: 'bg-vencido-tenue text-vencido',
    pendiente: 'bg-pendiente-tenue text-pendiente',
    revertido: 'bg-revertido-tenue text-revertido',
    info: 'bg-info-tenue text-info',
    neutro: 'bg-muted text-muted-foreground',
};

/** Tramo de mora por días de atraso (presentación; el bucket oficial lo calcula el backend). */
export function rolPorDiasAtraso(dias: number | null | undefined): RolEstado {
    if (!dias || dias <= 0) {
        return 'positivo';
    }

    return dias > 30 ? 'vencido' : 'pendiente';
}
