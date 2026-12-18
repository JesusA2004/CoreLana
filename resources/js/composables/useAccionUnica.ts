import { onScopeDispose, ref } from 'vue';
import type { Ref } from 'vue';
import { ErrorApi, uuidv7 } from '@/lib/api';

/**
 * Ejecuta una acción con efecto financiero una sola vez a la vez (docs/diseno-ui.md §4 BotonAccion /
 * AccionSensible):
 * - bloquea doble clic / Enter repetido;
 * - expone `mostrarEspera` solo tras 300 ms para no parpadear;
 * - conserva la misma `Idempotency-Key` entre reintentos hasta `reiniciar()` (nueva operación),
 *   de modo que un reintento tras error de red devuelve el resultado original del servidor.
 */
export function useAccionUnica<TArgs extends unknown[], TRes>(
    accion: (clave: string, ...args: TArgs) => Promise<TRes>,
): {
    ejecutar: (...args: TArgs) => Promise<TRes | undefined>;
    procesando: Ref<boolean>;
    mostrarEspera: Ref<boolean>;
    error: Ref<ErrorApi | Error | null>;
    resultado: Ref<TRes | null>;
    clave: Ref<string>;
    reiniciar: () => void;
} {
    const procesando = ref(false);
    const mostrarEspera = ref(false);
    const error = ref<ErrorApi | Error | null>(null);
    const resultado = ref<TRes | null>(null) as Ref<TRes | null>;
    const clave = ref(uuidv7());
    let temporizador: ReturnType<typeof setTimeout> | null = null;

    function limpiarTemporizador(): void {
        if (temporizador) {
            clearTimeout(temporizador);
            temporizador = null;
        }
    }

    async function ejecutar(...args: TArgs): Promise<TRes | undefined> {
        if (procesando.value) {
            return undefined;
        }

        procesando.value = true;
        error.value = null;
        temporizador = setTimeout(() => (mostrarEspera.value = true), 300);

        try {
            const r = await accion(clave.value, ...args);
            resultado.value = r;

            return r;
        } catch (e) {
            error.value = e instanceof Error ? e : new Error(String(e));

            // Errores de negocio definitivos (validación/permiso) liberan la clave: el usuario
            // corregirá datos y será otra operación. Red/5xx/409 conservan la clave para reintentar.
            if (e instanceof ErrorApi && (e.esValidacion || e.esProhibido)) {
                clave.value = uuidv7();
            }

            return undefined;
        } finally {
            limpiarTemporizador();
            procesando.value = false;
            mostrarEspera.value = false;
        }
    }

    function reiniciar(): void {
        clave.value = uuidv7();
        error.value = null;
        resultado.value = null;
    }

    onScopeDispose(limpiarTemporizador);

    return { ejecutar, procesando, mostrarEspera, error, resultado, clave, reiniciar };
}
