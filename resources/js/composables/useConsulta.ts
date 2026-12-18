import { onScopeDispose, ref, shallowRef, watch } from 'vue';
import type { Ref, ShallowRef, WatchSource } from 'vue';
import { ErrorApi } from '@/lib/api';

/**
 * Lectura reactiva de la API con estados cargando / error / datos y cancelación
 * (AbortController) cuando cambian las dependencias o se desmonta el componente.
 */
export function useConsulta<T>(
    cargar: (senal: AbortSignal) => Promise<T>,
    opciones: { inmediata?: boolean; dependencias?: WatchSource[] } = {},
): {
    datos: ShallowRef<T | null>;
    cargando: Ref<boolean>;
    error: ShallowRef<ErrorApi | Error | null>;
    recargar: () => Promise<void>;
} {
    const datos = shallowRef<T | null>(null);
    const cargando = ref(false);
    const error = shallowRef<ErrorApi | Error | null>(null);
    let control: AbortController | null = null;

    async function recargar(): Promise<void> {
        control?.abort();
        const actual = new AbortController();
        control = actual;
        cargando.value = true;
        error.value = null;

        try {
            const r = await cargar(actual.signal);

            if (!actual.signal.aborted) {
                datos.value = r;
            }
        } catch (e) {
            if (e instanceof DOMException && e.name === 'AbortError') {
                return;
            }

            if (!actual.signal.aborted) {
                error.value = e instanceof Error ? e : new Error(String(e));
            }
        } finally {
            if (control === actual) {
                cargando.value = false;
            }
        }
    }

    if (opciones.dependencias?.length) {
        watch(opciones.dependencias, () => void recargar());
    }

    if (opciones.inmediata !== false) {
        void recargar();
    }

    onScopeDispose(() => control?.abort());

    return { datos, cargando, error, recargar };
}
