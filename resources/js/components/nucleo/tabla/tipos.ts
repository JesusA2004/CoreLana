export type TipoCelda =
    | 'texto'
    | 'monto'
    | 'fecha'
    | 'fecha_hora'
    | 'estado'
    | 'clave'
    | 'entero'
    | 'porcentaje';

export type Columna<T> = {
    clave: string;
    etiqueta: string;
    tipo?: TipoCelda;
    /** Lee el valor de la fila; por defecto `fila[clave]` (admite rutas "cliente.nombre"). */
    valor?: (fila: T) => unknown;
    /** Moneda para celdas `monto` (por defecto MXN o `fila.moneda`). */
    moneda?: string | ((fila: T) => string | undefined);
    alinear?: 'izquierda' | 'derecha' | 'centro';
    /** Se puede ocultar desde el selector de columnas (por defecto sí). */
    ocultable?: boolean;
    visible?: boolean;
    ancho?: string;
};

export type OpcionFiltro = { valor: string; etiqueta: string };

export type DefinicionFiltro = {
    clave: string;
    etiqueta: string;
    tipo: 'texto' | 'seleccion' | 'fecha';
    opciones?: OpcionFiltro[];
    marcador?: string;
};

export type ValoresFiltro = Record<string, string>;

export type PaginaCursor<T> = {
    filas: T[];
    siguiente: string | null;
    anterior: string | null;
    total?: number | null;
};

export function leerRuta(objeto: unknown, ruta: string): unknown {
    let actual: unknown = objeto;

    for (const parte of ruta.split('.')) {
        if (actual === null || actual === undefined || typeof actual !== 'object') {
            return undefined;
        }

        actual = (actual as Record<string, unknown>)[parte];
    }

    return actual;
}

/**
 * Normaliza las variantes de paginación por cursor que hoy devuelve la API v1:
 * - `{ data, siguiente }` (caja sesiones/movimientos, pagos, reportes)
 * - `{ data, meta: { siguiente, anterior } }` (créditos)
 * - `{ data, meta: { siguiente_cursor, anterior_cursor } }` (seguridad sesiones)
 * - `{ data, meta: { next_cursor, prev_cursor } }` (ResourceCollection de Laravel)
 */
export function normalizarPagina<T>(respuesta: unknown): PaginaCursor<T> {
    const r = (respuesta ?? {}) as Record<string, unknown>;
    const meta = (r.meta && typeof r.meta === 'object' ? r.meta : {}) as Record<string, unknown>;
    const filas = Array.isArray(r.data) ? (r.data as T[]) : Array.isArray(respuesta) ? (respuesta as T[]) : [];
    const cursor = (...vs: unknown[]): string | null => {
        for (const v of vs) {
            if (typeof v === 'string' && v !== '') {
                return v;
            }
        }

        return null;
    };

    return {
        filas,
        siguiente: cursor(r.siguiente, meta.siguiente, meta.siguiente_cursor, meta.next_cursor, r.next_cursor),
        anterior: cursor(r.anterior, meta.anterior, meta.anterior_cursor, meta.prev_cursor, r.prev_cursor),
        total: typeof meta.total === 'number' ? meta.total : null,
    };
}
