import { router } from '@inertiajs/vue3';
import { useIntervalFn } from '@vueuse/core';
import { computed, reactive, ref } from 'vue';
import { segundosDeBloqueo } from '@/lib/acceso';

/**
 * Estado compartido entre las vistas de acceso y su layout persistente:
 * `saliendo` hace que el panel de marca se expanda a pantalla completa antes de entrar a la app.
 */
export const estadoAcceso = reactive({ saliendo: false });

/** Expande el panel (≈650 ms) y luego navega. Con movimiento reducido navega de inmediato. */
export function entrarALaApp(destino: string): void {
    const reducido = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    estadoAcceso.saliendo = true;
    window.setTimeout(
        () => {
            router.visit(destino, { replace: true, onFinish: () => (estadoAcceso.saliendo = false) });
        },
        reducido ? 0 : 720,
    );
}

/** Cuenta regresiva de bloqueo por intentos (429 / Retry-After). */
export function useBloqueo() {
    const restantes = ref(0);
    const { pause, resume } = useIntervalFn(
        () => {
            restantes.value = Math.max(0, restantes.value - 1);

            if (restantes.value === 0) {
                pause();
            }
        },
        1000,
        { immediate: false },
    );

    function iniciar(retryAfter: string | null | undefined, mensaje?: string): boolean {
        const s = segundosDeBloqueo(retryAfter, mensaje);

        if (!s) {
            return false;
        }

        restantes.value = s;
        resume();

        return true;
    }

    const texto = computed(() => {
        const m = Math.floor(restantes.value / 60);
        const s = restantes.value % 60;

        if (m > 0) {
            return `${m}:${String(s).padStart(2, '0')} minutos`;
        }

        return `${s} ${s === 1 ? 'segundo' : 'segundos'}`;
    });

    return { restantes, activo: computed(() => restantes.value > 0), iniciar, texto };
}
