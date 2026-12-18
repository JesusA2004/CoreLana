import { useDebounceFn } from '@vueuse/core';
import { computed, onScopeDispose, reactive, ref, shallowRef, watch } from 'vue';
import type { ComputedRef, Ref, ShallowRef } from 'vue';
import { normalizarPagina } from '@/components/nucleo/tabla/tipos';
import type { PaginaCursor, ValoresFiltro } from '@/components/nucleo/tabla/tipos';
import type { ValorConsulta } from '@/lib/api';

export type CargadorPagina<T> = (parametros: {
    cursor: string | null;
    filtros: ValoresFiltro;
    limite: number;
    senal: AbortSignal;
}) => Promise<{ data: T[] } | T[] | PaginaCursor<T>>;

/**
 * Estado de una tabla paginada por cursor en servidor. Mantiene la pila de cursores para
 * "Anterior" (el backend da `prev_cursor`, pero la pila permite volver aunque no lo dé),
 * aplica filtros con debounce y cancela la solicitud en curso al cambiarlos.
 */
export function useTablaCursor<T>(
    cargar: CargadorPagina<T>,
    opciones: { limite?: number; filtrosIniciales?: ValoresFiltro; inmediata?: boolean } = {},
): {
    filas: ShallowRef<T[]>;
    cargando: Ref<boolean>;
    error: ShallowRef<Error | null>;
    filtros: ValoresFiltro;
    pagina: Ref<number>;
    haySiguiente: ComputedRef<boolean>;
    hayAnterior: ComputedRef<boolean>;
    siguiente: () => void;
    anterior: () => void;
    recargar: () => Promise<void>;
    limpiarFiltros: () => void;
    filtrosActivos: ComputedRef<number>;
} {
    const limite = opciones.limite ?? 25;
    const filas = shallowRef<T[]>([]);
    const cargando = ref(false);
    const error = shallowRef<Error | null>(null);
    const filtros = reactive<ValoresFiltro>({ ...opciones.filtrosIniciales });
    const pilaCursores = ref<(string | null)[]>([null]);
    const pagina = ref(1);
    const proximo = ref<string | null>(null);
    let control: AbortController | null = null;

    async function cargarActual(): Promise<void> {
        control?.abort();
        const actual = new AbortController();
        control = actual;
        cargando.value = true;
        error.value = null;

        try {
            const cursor = pilaCursores.value[pagina.value - 1] ?? null;
            const respuesta = await cargar({ cursor, filtros: { ...filtros }, limite, senal: actual.signal });

            if (actual.signal.aborted) {
                return;
            }

            const p: PaginaCursor<T> = normalizarPagina<T>(respuesta);
            filas.value = p.filas;
            proximo.value = p.siguiente;
        } catch (e) {
            if (e instanceof DOMException && e.name === 'AbortError') {
                return;
            }

            if (!actual.signal.aborted) {
                error.value = e instanceof Error ? e : new Error(String(e));
                filas.value = [];
            }
        } finally {
            if (control === actual) {
                cargando.value = false;
            }
        }
    }

    function reiniciarYCargar(): void {
        pilaCursores.value = [null];
        pagina.value = 1;
        void cargarActual();
    }

    const conDebounce = useDebounceFn(reiniciarYCargar, 300);

    watch(
        () => ({ ...filtros }),
        () => void conDebounce(),
        { deep: true },
    );

    function siguiente(): void {
        if (!proximo.value || cargando.value) {
            return;
        }

        pilaCursores.value = [...pilaCursores.value.slice(0, pagina.value), proximo.value];
        pagina.value++;
        void cargarActual();
    }

    function anterior(): void {
        if (pagina.value <= 1 || cargando.value) {
            return;
        }

        pagina.value--;
        void cargarActual();
    }

    function limpiarFiltros(): void {
        for (const clave of Object.keys(filtros)) {
            filtros[clave] = '';
        }
    }

    if (opciones.inmediata !== false) {
        void cargarActual();
    }

    onScopeDispose(() => control?.abort());

    return {
        filas,
        cargando,
        error,
        filtros,
        pagina,
        haySiguiente: computed(() => proximo.value !== null),
        hayAnterior: computed(() => pagina.value > 1),
        siguiente,
        anterior,
        recargar: cargarActual,
        limpiarFiltros,
        filtrosActivos: computed(() => Object.values(filtros).filter((v) => v !== '' && v !== undefined).length),
    };
}

/** Convierte filtros + cursor en parámetros de consulta para la API. */
export function consultaDeTabla(
    parametros: { cursor: string | null; filtros: ValoresFiltro; limite: number },
    extra: Record<string, ValorConsulta> = {},
): Record<string, ValorConsulta> {
    return {
        ...extra,
        ...parametros.filtros,
        cursor: parametros.cursor ?? undefined,
        por_pagina: parametros.limite,
    };
}
