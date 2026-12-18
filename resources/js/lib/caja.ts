import type { Denominacion, RenglonConteo, Sesion } from '@/lib/api/tipos';

/** Arreglo `conteo` para la API a partir de las cantidades capturadas (omite renglones en cero). */
export function conteoParaApi(denominaciones: Denominacion[], cantidades: Record<string, number>): RenglonConteo[] {
    return denominaciones
        .filter((d) => d.activa)
        .map((d) => ({ tipo: d.tipo, valor: d.valor, cantidad: cantidades[`${d.tipo}:${d.valor}`] ?? 0 }))
        .filter((r) => r.cantidad > 0);
}

/**
 * Sesión de continuidad (ADR 0006): el backend aún no expone `es_continuidad`; se infiere de
 * `numero_ciclo === null` en una sesión no cancelada.
 */
export function esContinuidad(sesion: Pick<Sesion, 'numero_ciclo' | 'estado'> | null | undefined): boolean {
    return Boolean(sesion && sesion.numero_ciclo === null && sesion.estado !== 'cancelada');
}

export const ETIQUETA_ESTADO_SESION: Record<string, string> = {
    abierta: 'Abierta',
    en_corte: 'En corte',
    pendiente_entrega: 'Pendiente de entrega',
    cerrada: 'Cerrada',
    cancelada: 'Cancelada',
};
